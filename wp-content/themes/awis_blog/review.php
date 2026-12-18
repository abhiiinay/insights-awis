<?php
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/coordinator-auth.php';
require_once __DIR__ . '/includes/submissions.php';
require_once __DIR__ . '/includes/erp.php';
require_once __DIR__ . '/includes/student-store.php';

$_sr = rtrim($siteUrl, '/');
require_coordinator_login($_sr . '/coordinator-login');

$coord     = current_coordinator();
$inst_code = (string) ($coord['institution_code'] ?? '');
$inst_name = (string) ($coord['institution_name'] ?? '');
if ($inst_name === '' && $inst_code !== '' && function_exists('erp_get_institution_name')) {
    $inst_name = erp_get_institution_name($inst_code);
    if ($inst_name !== '' && isset($_SESSION['awis_coordinator']) && is_array($_SESSION['awis_coordinator'])) {
        $_SESSION['awis_coordinator']['institution_name'] = $inst_name;
    }
}
$inst_display = $inst_name !== '' ? $inst_name : ($inst_code !== '' ? ('Institution ' . $inst_code) : '');

// ── AJAX Endpoint: Student Register Number Verification in ERP Database ───────
if (isset($_GET['ajax_verify_student'])) {
    header('Content-Type: application/json; charset=utf-8');
    $reg = erp_normalise_reg((string) ($_GET['reg'] ?? ''));
    if ($reg === '') {
        echo json_encode(['ok' => false, 'error' => 'Please enter a student register number.']);
        exit;
    }

    $stu = erp_get_student($reg);
    if ($stu === null) {
        echo json_encode(['ok' => false, 'error' => 'Unable to connect to the ERP database. Please try again in a moment.']);
        exit;
    }
    if (empty($stu['found'])) {
        echo json_encode(['ok' => false, 'error' => 'Register number "' . $reg . '" was not found in the ERP database.']);
        exit;
    }
    if (empty($stu['active'])) {
        echo json_encode(['ok' => false, 'error' => 'This student record shows they are no longer actively enrolled.']);
        exit;
    }

    $stu_inst = trim((string) ($stu['institution_code'] ?? ''));
    $my_inst  = trim((string) $inst_code);
    if ($my_inst !== '' && $my_inst !== '0' && $stu_inst !== $my_inst) {
        $inst_label = !empty($stu['institution_name']) ? ($stu['institution_name'] . ' (Code ' . $stu_inst . ')') : ('Institution ' . $stu_inst);
        echo json_encode([
            'ok'                   => false,
            'institution_mismatch' => true,
            'error'                => 'This student belongs to another institution: ' . $inst_label . '. You can only submit for Institution ' . $my_inst . '.',
            'student'              => [
                'register_number'  => (string) ($stu['register_number'] ?? $reg),
                'name'             => (string) ($stu['display_name'] ?? $reg),
                'institution_code' => $stu_inst,
                'institution_name' => (string) ($stu['institution_name'] ?? ''),
            ]
        ]);
        exit;
    }

    if (!empty($stu['minor']) && empty($stu['consent'])) {
        echo json_encode([
            'ok'              => false,
            'consent_missing' => true,
            'error'           => 'This student is under 18 and has no parental consent form on file in the ERP.',
            'student'         => [
                'register_number'  => (string) ($stu['register_number'] ?? $reg),
                'name'             => (string) ($stu['display_name'] ?? $reg),
                'institution_code' => $stu_inst,
                'institution_name' => (string) ($stu['institution_name'] ?? ''),
            ]
        ]);
        exit;
    }

    echo json_encode([
        'ok'      => true,
        'student' => [
            'register_number'  => (string) ($stu['register_number'] ?? $reg),
            'name'             => (string) ($stu['display_name'] ?? $reg),
            'institution_code' => $stu_inst,
            'institution_name' => (string) ($stu['institution_name'] ?? ''),
            'program'          => (string) ($stu['program'] ?? ''),
            'class_label'      => (string) ($stu['class_label'] ?? ''),
            'active'           => !empty($stu['active']),
            'minor'            => !empty($stu['minor']),
            'consent'          => !empty($stu['consent']),
        ]
    ]);
    exit;
}

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

$categories = ['Article', 'Essay', 'Poem', 'Story'];

// ── Handle Action POSTs (Detail View) ─────────────────────────────────────────
$action_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['return_to_student', 'forward_to_admin', 'approve_edit_request', 'decline_edit_request'], true)) {
    $action = field('action', 40);
    $sub_id = field('submission_id', 40);

    // Look up submission and strictly enforce institution check on write
    $sub = submission_find($sub_id);
    if (!$sub || ($inst_code !== '' && $inst_code !== '0' && trim((string)($sub['institution_code'] ?? '')) !== trim((string)$inst_code))) {
        http_response_code(404);
        $pageTitle = "Not found";
        require __DIR__ . '/includes/header.php';
        echo '<main class="wrap" style="padding:80px 20px;text-align:center"><h1>Piece not found</h1><p style="color:var(--mute);margin:16px 0 24px">This piece does not exist or you do not have permission to view it.</p><a class="btn" href="' . e($_sr) . '/review">Back to submissions</a></main>';
        require __DIR__ . '/includes/footer.php';
        exit;
    }

    if (!csrf_ok()) {
        $action_error = 'Session expired. Please refresh and try again.';
    } elseif ($action === 'return_to_student') {
        if ($sub['status'] !== 'Pending Review' && $sub['status'] !== 'Returned by Admin') {
            $action_error = 'Only pieces waiting for coordinator review or returned by admin can be sent to the student.';
        } else {
            $fb = field('feedback', 4000);
            if (mb_strlen($fb) < 10) {
                $action_error = 'Feedback is required and must be at least 10 characters long.';
            } else {
                $is_admin_return = ($sub['status'] === 'Returned by Admin');
                submission_update($sub_id, function (array &$s) use ($fb, $coord, $is_admin_return) {
                    $s['status']   = 'Needs Revision';
                    $s['feedback'] = $fb;
                    $s['history'][] = [
                        'at'     => current_time('mysql'),
                        'by'     => $coord['username'],
                        'action' => $is_admin_return ? 'Sent to student for revision (Admin return)' : 'Returned for revision',
                        'note'   => $fb,
                    ];
                });
                portal_log('review', $coord['username'], "return $sub_id");
                $_SESSION['flash'] = $is_admin_return
                    ? 'Revision feedback sent to the student. The submission is now in "Returned to student".'
                    : 'Submission returned to student with your feedback.';
                header('Location: ' . $_sr . '/review?id=' . urlencode($sub_id));
                exit;
            }
        }
    } elseif ($action === 'forward_to_admin') {
        if ($sub['status'] !== 'Pending Review' && $sub['status'] !== 'Returned by Admin') {
            $action_error = 'Only pieces currently waiting for coordinator review or returned by admin can be forwarded.';
        } else {
            $note = field('coord_note', 2000);
            $is_resubmit = ($sub['status'] === 'Returned by Admin');
            submission_update($sub_id, function (array &$s) use ($note, $coord, $is_resubmit) {
                $s['status'] = 'Pending Admin Approval';
                $s['history'][] = [
                    'at'     => current_time('mysql'),
                    'by'     => $coord['username'],
                    'action' => $is_resubmit ? 'Resubmitted to admin' : 'Forwarded to admin',
                    'note'   => $note !== '' ? $note : ($is_resubmit ? 'Resubmitted by coordinator' : 'Approved by coordinator'),
                ];
            });
            portal_log('review', $coord['username'], "forward $sub_id");
            $_SESSION['flash'] = $is_resubmit
                ? 'Submission resubmitted to admin for publishing approval.'
                : 'Submission forwarded to admin for publishing approval.';
            header('Location: ' . $_sr . '/review?id=' . urlencode($sub_id));
            exit;
        }
    } elseif ($action === 'approve_edit_request') {
        $er = function_exists('awis_get_edit_request') ? awis_get_edit_request($sub_id) : null;
        if (!$er || ($er['state'] ?? '') !== 'pending_coordinator') {
            $action_error = 'No pending edit request from the student was found for this piece.';
        } else {
            $er['state'] = 'pending_admin';
            $er['coord_approved_at'] = current_time('mysql');
            $er['coord_approved_by'] = $coord['username'];
            awis_set_edit_request($sub_id, $er);
            submission_update($sub_id, function (array &$s) use ($coord) {
                $s['history'][] = [
                    'at'     => current_time('mysql'),
                    'by'     => $coord['username'],
                    'action' => 'Edit request approved by coordinator',
                    'note'   => 'Coordinator approved student edit request and forwarded to admin',
                ];
            });
            portal_log('review', $coord['username'], "approve_edit $sub_id");
            $_SESSION['flash'] = 'Edit request approved and sent to Admin for final approval.';
            header('Location: ' . $_sr . '/review?id=' . urlencode($sub_id));
            exit;
        }
    } elseif ($action === 'decline_edit_request') {
        $er = function_exists('awis_get_edit_request') ? awis_get_edit_request($sub_id) : null;
        if (!$er || ($er['state'] ?? '') !== 'pending_coordinator') {
            $action_error = 'No pending edit request from the student was found for this piece.';
        } else {
            $er['state'] = 'declined';
            $er['declined_at'] = current_time('mysql');
            $er['declined_by'] = $coord['username'];
            awis_set_edit_request($sub_id, $er);
            submission_update($sub_id, function (array &$s) use ($coord) {
                $s['history'][] = [
                    'at'     => current_time('mysql'),
                    'by'     => $coord['username'],
                    'action' => 'Edit request declined by coordinator',
                    'note'   => 'Coordinator declined student edit request',
                ];
            });
            portal_log('review', $coord['username'], "decline_edit $sub_id");
            $_SESSION['flash'] = 'Student edit request has been declined.';
            header('Location: ' . $_sr . '/review?id=' . urlencode($sub_id));
            exit;
        }
    }
}

// ── Handle Inline Editor Image Upload (AJAX) ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_editor_image') {
    header('Content-Type: application/json; charset=utf-8');
    if (!csrf_ok()) {
        echo json_encode(['ok' => false, 'error' => 'Session expired. Please refresh and try again.']);
        exit;
    }
    if (empty($_FILES['inline_image']) || $_FILES['inline_image']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['ok' => false, 'error' => 'No image was uploaded or an upload error occurred.']);
        exit;
    }
    $file = $_FILES['inline_image'];
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $info = @getimagesize($file['tmp_name']);
    $mime = $info['mime'] ?? '';
    if (!isset($allowed[$mime])) {
        echo json_encode(['ok' => false, 'error' => 'Only JPG, PNG, GIF or WebP images are accepted.']);
        exit;
    }
    if ($file['size'] > 2 * 1024 * 1024) {
        echo json_encode(['ok' => false, 'error' => 'Image is not suitable: file size must be 2 MB or less.']);
        exit;
    }
    $updir = __DIR__ . '/images/uploads';
    if (!is_dir($updir)) mkdir($updir, 0755, true);
    $safe_id = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) ($coord['username'] ?? 'coord'));
    $fname   = 'inline_coord_' . $safe_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    if (move_uploaded_file($file['tmp_name'], $updir . '/' . $fname)) {
        echo json_encode(['ok' => true, 'url' => 'images/uploads/' . $fname]);
        exit;
    } else {
        echo json_encode(['ok' => false, 'error' => 'Failed to save uploaded image.']);
        exit;
    }
}

// ── Handle Submit on Behalf of a Student (review.php?new=1) ───────────────────
$is_new_view = isset($_GET['new']);
$new_error   = [];
$student_prefill = null;
$prefill_reg = '';

if ($is_new_view && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'coord_submit_work') {
    $prefill_reg = erp_normalise_reg(field('register_number', 40));
    $stu_check   = ($prefill_reg !== '') ? erp_get_student($prefill_reg) : null;

    if (!csrf_ok()) {
        $new_error[] = 'Session expired. Please refresh and try again.';
    } elseif ($prefill_reg === '') {
        $new_error[] = 'Please enter a student register number.';
    } elseif ($stu_check === null) {
        $new_error[] = 'We can’t reach the ERP database right now. Try again in a few minutes.';
    } elseif (empty($stu_check['found'])) {
        $new_error[] = 'Student register number "' . $prefill_reg . '" was not found in the ERP database.';
    } elseif (empty($stu_check['active'])) {
        $new_error[] = 'This student record shows they are no longer actively enrolled.';
    } elseif ($inst_code !== '' && $inst_code !== '0' && trim((string)($stu_check['institution_code'] ?? '')) !== trim((string)$inst_code)) {
        $inst_label = !empty($stu_check['institution_name']) ? ($stu_check['institution_name'] . ' (Code ' . $stu_check['institution_code'] . ')') : ('Institution ' . $stu_check['institution_code']);
        $new_error[] = 'This student belongs to another institution: ' . e($inst_label) . '. You can only submit for ' . e($inst_display) . '.';
    } elseif (!empty($stu_check['minor']) && empty($stu_check['consent'])) {
        $new_error[] = 'This student is under 18 and has no parental consent form on file in the ERP.';
    } else {
        $title    = field('title', 160);
        $category = field('category', 60);
        if (strcasecmp($category, 'Poetry') === 0) $category = 'Poem';
        if (strcasecmp($category, 'Short Story') === 0 || strcasecmp($category, 'Stories') === 0) $category = 'Story';
        if (strcasecmp($category, 'Articles') === 0) $category = 'Article';
        if (strcasecmp($category, 'Essays') === 0) $category = 'Essay';
        $raw_content = field('content', 500000);
        $content  = function_exists('awis_clean_html') ? awis_clean_html($raw_content) : $raw_content;

        if (mb_strlen($title) < 2) $new_error[] = 'Please enter a title (at least 2 characters).';
        if (!in_array($category, $categories, true)) $new_error[] = 'Please choose a valid category.';

        $raw_text       = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain_text     = trim(preg_replace('/[\s\x{00a0}\x{200b}]+/u', ' ', $raw_text));
        $has_inline_img = (strpos($content, '<img') !== false);
        if (mb_strlen($plain_text) < 30 && !$has_inline_img) {
            $new_error[] = 'Content is too short (at least 30 characters required).';
        }

        // Optional image upload with strict getimagesize check
        $image_path = '';
        if (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
            $info    = @getimagesize($_FILES['image']['tmp_name']);
            $mime    = $info['mime'] ?? '';
            if (!isset($allowed[$mime])) {
                $new_error[] = 'Only JPG, PNG, GIF or WebP images are accepted.';
            } elseif ($_FILES['image']['size'] > 5 * 1024 * 1024) {
                $new_error[] = 'Image must be under 5 MB.';
            } else {
                $updir = __DIR__ . '/images/uploads';
                if (!is_dir($updir)) mkdir($updir, 0755, true);
                $safe_id = preg_replace('/[^A-Za-z0-9_-]/', '-', $prefill_reg);
                $fname   = 'coord_' . $safe_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
                if (move_uploaded_file($_FILES['image']['tmp_name'], $updir . '/' . $fname)) {
                    $image_path = 'images/uploads/' . $fname;
                } else {
                    $new_error[] = 'Could not save the image. Please try again.';
                }
            }
        }

        if (!$new_error) {
            $record = [
                'student_id'       => $prefill_reg,
                'name'             => (string) ($stu_check['display_name'] ?? $prefill_reg),
                'institution'      => (string) ($stu_check['institution_name'] ?? ''),
                'institution_code' => (string) ($stu_check['institution_code'] ?? $inst_code),
                'program'          => (string) ($stu_check['program'] ?? ''),
                'year'             => (string) ($stu_check['class_label'] ?? ''),
                'title'            => $title,
                'category'         => $category,
                'content'          => $content,
                'image'            => $image_path,
                'status'           => 'Pending Admin Approval',
                'feedback'         => '',
                'submitted_by'     => $coord['username'],
                'history'          => [
                    [
                        'at'     => current_time('mysql'),
                        'by'     => $coord['username'],
                        'action' => 'Submitted by coordinator',
                        'note'   => 'Direct submission on behalf of student',
                    ]
                ],
                'time'             => current_time('mysql'),
            ];

            $new_id = submission_create($record);
            if ($new_id) {
                portal_log('review', $coord['username'], "submit-for-student $new_id");
                $_SESSION['flash'] = 'Submission created for ' . e($record['name']) . ' and forwarded to admin.';
                header('Location: ' . $_sr . '/review?id=' . urlencode($new_id));
                exit;
            } else {
                $new_error[] = 'Failed to save submission. Please try again.';
            }
        }
    }
}

// ── Detail View: review.php?id=... ────────────────────────────────────────────
$detail_id = isset($_GET['id']) ? trim((string) $_GET['id']) : null;
$detail_sub = null;
$student_consent_info = null;

if ($detail_id !== null && !$is_new_view) {
    $detail_sub = submission_find($detail_id);

    // Strictly enforce institution check: if not matching, show exact same 404
    if (!$detail_sub || ($inst_code !== '' && $inst_code !== '0' && trim((string)($detail_sub['institution_code'] ?? '')) !== trim((string)$inst_code))) {
        http_response_code(404);
        $pageTitle = "Not found";
        require __DIR__ . '/includes/header.php';
        ?>
        <main class="wrap" style="padding:90px 20px;text-align:center">
          <div style="max-width:540px;margin:0 auto;background:#fff;border:1px solid var(--line);border-radius:24px;padding:48px;box-shadow:0 10px 30px rgba(11,11,12,.06)">
            <h1 style="font:700 2rem var(--display);letter-spacing:-.03em;margin-bottom:12px">Piece not found</h1>
            <p style="color:var(--mute);font-size:15px;line-height:1.6;margin-bottom:28px">This piece does not exist or does not belong to your institution.</p>
            <a class="btn" href="<?= e($_sr) ?>/review">Back to submissions</a>
          </div>
        </main>
        <?php
        require __DIR__ . '/includes/footer.php';
        exit;
    }

    // Consent check from ERP (under-18 check, never showing DOB or phone)
    $erp_check = erp_get_student($detail_sub['student_id']);
    if ($erp_check && !empty($erp_check['minor'])) {
        $student_consent_info = !empty($erp_check['consent']) ? 'received' : 'missing';
    }
}

// ── Page Header / Chrome ──────────────────────────────────────────────────────
$pageTitle = $is_new_view ? 'Submit on Behalf of Student' : ($detail_sub ? $detail_sub['title'] : 'Coordinator Review');
$active    = 'review';
require __DIR__ . '/includes/header.php';
?>
<style>
/* ── Coordinator Review Portal Styles (Modern Editorial) ─────────────────── */
.coord-topbar{background:#fff;border-bottom:1px solid var(--line);padding:14px 0;margin-bottom:32px}
.coord-topbar .wrap{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}
.coord-user{display:flex;align-items:center;gap:12px}
.coord-badge{width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg,var(--accent),#2b7cb3);border:1px solid rgba(0,0,0,.08);display:grid;place-items:center;font:700 13px var(--display);color:#fff}
.coord-user b{display:block;font:700 14px var(--sans)}
.coord-user span{color:var(--mute);font-size:13px}
.coord-actions{display:flex;align-items:center;gap:10px}
.coord-logout{color:var(--mute);font:600 13px var(--sans);text-decoration:none;border:1px solid var(--line);border-radius:999px;padding:6px 14px;transition:all .2s}
.coord-logout:hover{border-color:var(--ink);color:var(--ink)}

/* Flash alert */
.c-flash{background:#f0fdf4;border:1px solid #bbf7d0;border-radius:14px;padding:14px 18px;margin-bottom:28px;font:500 14px var(--sans);display:flex;align-items:center;gap:10px;color:#15803d}
.c-flash svg{flex:none;color:#16a34a}
.c-err{background:#fef2f2;border:1px solid #fecaca;border-radius:14px;padding:14px 18px;margin-bottom:28px;font:500 14px var(--sans);color:#991b1b}

/* Review tabs */
.rev-tabs{display:flex;gap:8px;margin-bottom:28px;flex-wrap:wrap;max-width:100%}
.rev-tab{padding:8px 16px;font:600 13px var(--sans);text-decoration:none;color:var(--text);border:1px solid #d4d4d8;border-radius:999px;background:#fff;display:inline-flex;align-items:center;gap:8px;transition:all .2s}
.rev-tab.active{background:var(--ink);border-color:var(--ink);color:#fff}
.rev-tab:hover:not(.active){border-color:var(--ink);color:var(--ink)}
.rev-tab .count-badge{display:inline-grid;place-items:center;min-width:20px;height:20px;padding:0 6px;border-radius:999px;font:700 11px var(--sans);background:#f4f4f5;color:var(--text)}
.rev-tab.active .count-badge{background:rgba(255,255,255,.25);color:#fff}

/* Search and toolbar */
.rev-toolbar{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:24px;flex-wrap:wrap}
.rev-search{display:flex;gap:8px;flex:1;max-width:440px}
.rev-search input{flex:1;padding:10px 18px;border:1px solid var(--line);border-radius:999px;font-size:14px;background:#fff;transition:border-color .2s,box-shadow .2s}
.rev-search input:focus{border-color:var(--accent);outline:none;box-shadow:0 0 0 3px rgba(26,83,135,.12)}
.rev-search button{padding:10px 18px;border:1px solid var(--ink);border-radius:999px;background:var(--ink);color:#fff;font:600 13px var(--sans);cursor:pointer;transition:all .2s}
.rev-search button:hover{background:var(--accent);border-color:var(--accent)}

/* Table / list */
.rev-table-wrap{border:1px solid var(--line);border-radius:20px;overflow-x:auto;-webkit-overflow-scrolling:touch;background:#fff;box-shadow:0 10px 30px rgba(11,11,12,.04)}
.rev-table{width:100%;border-collapse:collapse;text-align:left}
.rev-table th{background:var(--alt);padding:14px 20px;font:600 11px var(--sans);text-transform:uppercase;letter-spacing:.06em;color:var(--mute);border-bottom:1px solid var(--line)}
.rev-table td{padding:16px 20px;border-bottom:1px solid var(--line);vertical-align:middle;font-size:14px}
.rev-table tr:last-child td{border-bottom:none}
.rev-table tr:hover td{background:rgba(26,83,135,.02)}
.rev-title{font:700 1rem var(--display);letter-spacing:-.02em;color:var(--ink);text-decoration:none;display:block}
.rev-title:hover{color:var(--accent)}
.rev-badge{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;border:1px solid var(--line);font:600 11px var(--sans)}
.tag-coordinator{background:var(--alt);margin-left:6px;font-size:11px;padding:2px 8px;color:var(--mute)}

/* Detail view */
.detail-grid{display:grid;grid-template-columns:1.8fr 1.2fr;gap:40px;align-items:start;margin-top:28px}
.detail-card{background:#fff;border:1px solid var(--line);border-radius:24px;padding:clamp(24px,4vw,40px);box-shadow:0 10px 30px rgba(11,11,12,.04)}
.detail-meta{display:grid;grid-template-columns:1fr 1fr;gap:14px;padding:18px 20px;background:var(--alt);border:1px solid var(--line);border-radius:16px;margin:24px 0}
.detail-meta small{display:block;font:700 11px var(--sans);text-transform:uppercase;letter-spacing:.06em;color:var(--mute);margin-bottom:3px}
.detail-meta strong{font:600 14px var(--sans);color:var(--ink)}
.consent-badge{display:inline-flex;align-items:center;gap:6px;padding:4px 12px;border-radius:999px;border:1px solid var(--line);font:600 12px var(--sans)}
.consent-ok{background:#f0fdf4;border-color:#bbf7d0;color:#15803d}
.consent-missing{background:#fefce8;border-color:#fef08a;color:#854d0e}
.piece-content{margin:28px 0;line-height:1.85;font-size:1.1rem;font-family:var(--serif)}
.piece-content::after{content:"";display:table;clear:both}
.piece-content figure,.piece-content .article-inline-img{margin:24px 0;max-width:100%;position:relative}
.piece-content figure img,.piece-content .article-inline-img img{display:block;max-width:100%;height:auto;border-radius:12px;border:1px solid var(--line)}
.piece-content figure.align-center,.piece-content .article-inline-img.align-center{margin-left:auto;margin-right:auto;text-align:center;clear:both}
.piece-content figure.align-center img,.piece-content .article-inline-img.align-center img{margin:0 auto}
.piece-content figure.align-left,.piece-content .article-inline-img.align-left{float:left;margin:8px 22px 16px 0;max-width:44%;clear:left;text-align:left}
.piece-content figure.align-right,.piece-content .article-inline-img.align-right{float:right;margin:8px 0 16px 22px;max-width:44%;clear:right;text-align:right}
.piece-content figcaption,.piece-content .article-inline-img figcaption{font-size:13px;color:var(--mute);margin-top:6px;font-style:italic;text-align:center;display:block}
.piece-content h2{font-size:1.5rem;font-weight:700;margin:28px 0 12px;color:var(--ink);clear:both;font-family:var(--display);letter-spacing:-.025em}
.piece-content h3{font-size:1.25rem;font-weight:700;margin:22px 0 10px;color:var(--ink);clear:both;font-family:var(--display);letter-spacing:-.02em}
.piece-content p{margin-bottom:16px;line-height:1.85}
.piece-content blockquote{border-left:3px solid var(--accent);padding:10px 18px;margin:20px 0;background:var(--alt);font-style:italic;border-radius:0 10px 10px 0;clear:both}
.piece-content ul,.piece-content ol{padding-left:24px;margin-bottom:18px}
.piece-content hr{border:none;border-top:1px dashed var(--line);margin:24px 0;clear:both}
.piece-content .img-inline-tools,.piece-content .awis-img-tools{display:none!important}
.piece-image{width:100%;max-height:360px;object-fit:cover;border:1px solid var(--line);border-radius:16px;margin-bottom:24px}

/* History */
.history-wrap{margin-top:20px}
.history-item{padding:12px 0;border-bottom:1px dashed var(--line);font-size:13px}
.history-item:last-child{border-bottom:none}
.history-item b{color:var(--ink);font-weight:600}
.history-item span{color:var(--mute);font-size:12px;display:block;margin-top:2px}

/* Action forms */
.action-box{background:#fff;border:1px solid var(--line);border-radius:20px;padding:24px;margin-bottom:20px;box-shadow:0 6px 20px rgba(11,11,12,.03)}
.action-box h3{font:700 1.2rem var(--display);letter-spacing:-.025em;margin-bottom:6px}
.action-box p{color:var(--mute);font-size:13px;margin-bottom:16px}
.action-box textarea{width:100%;padding:12px 14px;border:1px solid var(--line);border-radius:12px;font:inherit;font-size:14px;margin-bottom:14px;transition:border-color .2s,box-shadow .2s}
.action-box textarea:focus{border-color:var(--accent);outline:none;box-shadow:0 0 0 3px rgba(26,83,135,.12)}
.btn-return{background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:999px;font-weight:600;font-size:13px}
.btn-return:hover{background:#b91c1c;color:#fff}
.btn-forward{background:var(--ink);border:1px solid var(--ink);color:#fff;border-radius:999px;font-weight:600;font-size:13px}
.btn-forward:hover{background:var(--accent);border-color:var(--accent)}

@media(max-width:900px){
  .detail-grid{grid-template-columns:1fr}
  .rev-table th:nth-child(3),.rev-table td:nth-child(3){display:none}
  .rev-search{max-width:100%;width:100%}
  .rev-search input{min-width:0;flex:1}
  .rev-tabs{gap:8px;margin-bottom:20px}
  .rev-tab{padding:8px 14px;font-size:13px}
  .rev-table th,.rev-table td{padding:12px 14px;white-space:nowrap}
  .rev-title{white-space:normal;min-width:140px}
}
@media(max-width:560px){
  .coord-topbar .wrap{flex-direction:column;align-items:flex-start;gap:12px}
  .coord-actions{width:100%;justify-content:space-between}
  .rev-toolbar{flex-direction:column;align-items:flex-start;gap:12px}
}
@keyframes spin { to { transform: rotate(360deg); } }
.reg-spinner { display: inline-block; width: 14px; height: 14px; border: 2px solid rgba(0,0,0,.15); border-top-color: var(--accent); border-radius: 50%; animation: spin .7s linear infinite; vertical-align: middle; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: translateY(0); } }
</style>

<!-- Coordinator Top Bar -->
<div class="coord-topbar">
  <div class="wrap">
    <div class="coord-user">
      <div class="coord-badge"><?= e(mb_strtoupper(mb_substr($coord['name'] ?? 'C', 0, 1))) ?></div>
      <div>
        <b><?= e($coord['name']) ?></b>
        <span>Coordinator · <strong><?= e($inst_display) ?></strong></span>
      </div>
    </div>
    <div class="coord-actions">
      <?php if (!$is_new_view): ?>
        <a class="btn" href="<?= e($_sr) ?>/review?new=1" style="padding:8px 18px;font-size:13px">+ Submit for student</a>
      <?php else: ?>
        <a class="btn line" href="<?= e($_sr) ?>/review" style="padding:8px 18px;font-size:13px">← Submissions list</a>
      <?php endif; ?>
      <a class="coord-logout" href="coordinator-login?logout=1">Log out</a>
    </div>
  </div>
</div>

<main class="wrap" style="padding-bottom:80px">

  <?php if ($flash): ?>
    <div class="c-flash" role="status">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
      <?= e($flash) ?>
    </div>
  <?php endif; ?>

  <?php if ($action_error): ?>
    <div class="c-err" role="alert"><?= e($action_error) ?></div>
  <?php endif; ?>

  <!-- ══════════════════════════════════════════════════════════════════════════
       VIEW 1: SUBMIT ON BEHALF OF A STUDENT (review.php?new=1)
       ══════════════════════════════════════════════════════════════════════════ -->
  <?php if ($is_new_view): ?>

    <div style="max-width:760px;margin:0 auto">
      <div class="pagehead" style="margin-bottom:28px">
        <a href="<?= e($_sr) ?>/review" style="font-weight:600;font-size:14px;color:var(--mute);text-decoration:none;display:inline-flex;align-items:center;gap:6px;margin-bottom:12px">← Back to submissions</a>
        <h1 style="font:700 clamp(2rem,4vw,2.6rem) var(--display);letter-spacing:-.035em;margin-top:4px">Submit on behalf of a student</h1>
        <p class="lead">Submit creative work for a student enrolled at <b><?= e($inst_display) ?></b>. It will be sent directly to admin for publishing approval.</p>
      </div>

      <?php if ($new_error): ?>
        <div class="c-err" role="alert" style="margin-bottom:24px">
          <b>Please fix the following:</b>
          <ul style="margin:8px 0 0 18px;padding:0">
            <?php foreach ($new_error as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= e($_sr) ?>/review?new=1" enctype="multipart/form-data" id="coord-submit-form" style="background:#fff;border:1px solid var(--line);border-radius:24px;padding:clamp(24px,4vw,40px);box-shadow:0 10px 30px rgba(11,11,12,.04)" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="coord_submit_work">

        <!-- Student Register Number with Live DB Verification -->
        <div class="field" style="margin-bottom:24px">
          <label for="n-reg" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <span>Student register number <span style="color:#dc2626">*</span></span>
            <span id="reg-verifying-indicator" style="font-size:12px;color:var(--mute);display:none;align-items:center;gap:6px">
              <span class="reg-spinner"></span> Checking ERP database...
            </span>
          </label>
          <div style="display:flex;gap:10px;align-items:stretch;margin-top:6px">
            <input id="n-reg" name="register_number" value="<?= e($prefill_reg) ?>" autocomplete="off" autocapitalize="characters" placeholder="e.g. M2001243004" required style="flex:1;text-transform:uppercase;letter-spacing:.03em;font-weight:600">
            <button type="button" id="btn-verify-reg" class="btn line" style="padding:0 22px;white-space:nowrap;font-size:13px;font-weight:700;border-radius:999px;cursor:pointer">Verify</button>
          </div>
          <small style="color:var(--mute);margin-top:6px;display:block">
            Must be an active student enrolled at <b><?= e($inst_display) ?></b>. Click <b>Verify</b> or press Enter to check student details in the ERP.
          </small>

          <!-- Result box for AJAX verification -->
          <div id="reg-status-box" style="margin-top:12px;<?= (!empty($stu_check) && !empty($stu_check['found']) && (empty($inst_code) || $inst_code === '0' || trim((string)($stu_check['institution_code'] ?? '')) === trim((string)$inst_code))) ? '' : 'display:none;' ?>">
            <?php if (!empty($stu_check) && !empty($stu_check['found']) && (empty($inst_code) || $inst_code === '0' || trim((string)($stu_check['institution_code'] ?? '')) === trim((string)$inst_code))): ?>
              <div class="reg-card-verified" style="display:flex;align-items:center;gap:14px;background:#f0fdf4;border:1.5px solid #86efac;border-radius:16px;padding:14px 18px">
                <div style="width:36px;height:36px;border-radius:50%;background:#16a34a;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:17px;flex:none">✓</div>
                <div style="flex:1">
                  <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <strong style="color:#15803d;font-size:15px"><?= e($stu_check['display_name']) ?></strong>
                    <span style="background:#dcfce7;color:#166534;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;padding:2px 8px;border-radius:999px">Verified in ERP</span>
                  </div>
                  <div style="font-size:13px;color:#166534;margin-top:3px">
                    <span>Reg: <b><?= e($stu_check['register_number']) ?></b></span> · 
                    <span><?= e($stu_check['class_label']) ?> <?= e($stu_check['program']) ?></span> · 
                    <span><?= e($stu_check['institution_name']) ?></span>
                  </div>
                </div>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <div class="field" style="margin-bottom:20px">
          <label for="n-title">Title <span style="color:#dc2626">*</span></label>
          <input id="n-title" name="title" value="<?= e(field('title', 160)) ?>" placeholder="Title of the poem, story or essay" required>
        </div>

        <div class="field" style="margin-bottom:20px">
          <label for="n-cat">Category <span style="color:#dc2626">*</span></label>
          <select id="n-cat" name="category" required>
            <option value="">Choose a category</option>
            <?php $sel_cat = field('category', 60); foreach ($categories as $cat): ?>
              <option value="<?= e($cat) ?>" <?= $sel_cat === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field" style="margin-bottom:20px">
          <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:6px">
            <label for="wk-editor" style="margin:0">
              Content &amp; Article Body <span style="color:#dc2626">*</span>
            </label>
            <span class="editor-mode-badge">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
              Rich Editor
            </span>
          </div>

          <!-- Rich Editor Shell -->
          <div class="awis-editor-container" id="awisEditorContainer">
            <!-- Formatting Toolbar -->
            <div class="editor-toolbar" id="editorToolbar" role="toolbar" aria-label="Writing Formatting Toolbar">
              <div class="tb-group">
                <button type="button" class="tb-btn" data-cmd="formatBlock" data-val="p" title="Normal Paragraph (P)"><b>P</b></button>
                <button type="button" class="tb-btn" data-cmd="formatBlock" data-val="h2" title="Large Heading (H2)"><b>H2</b></button>
                <button type="button" class="tb-btn" data-cmd="formatBlock" data-val="h3" title="Subheading (H3)"><b>H3</b></button>
              </div>
              <div class="tb-sep"></div>
              <div class="tb-group">
                <select class="tb-select" id="tbFontSize" title="Font Size" aria-label="Font Size">
                  <option value="">Size</option>
                  <option value="12px">12px</option>
                  <option value="14px">14px</option>
                  <option value="16px">16px</option>
                  <option value="18px">18px</option>
                  <option value="20px">20px</option>
                  <option value="24px">24px</option>
                  <option value="28px">28px</option>
                  <option value="32px">32px</option>
                </select>
              </div>
              <div class="tb-sep"></div>
              <div class="tb-group">
                <button type="button" class="tb-btn" data-cmd="bold" title="Bold (Ctrl+B)"><b>B</b></button>
                <button type="button" class="tb-btn" data-cmd="italic" title="Italic (Ctrl+I)"><i>I</i></button>
                <button type="button" class="tb-btn" data-cmd="underline" title="Underline (Ctrl+U)"><u>U</u></button>
                <button type="button" class="tb-btn" data-cmd="strikeThrough" title="Strikethrough"><s>S</s></button>
              </div>
              <div class="tb-sep"></div>
              <div class="tb-group">
                <button type="button" class="tb-btn" data-cmd="justifyLeft" title="Align Left">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="15" y2="12"/><line x1="3" y1="18" x2="18" y2="18"/></svg>
                </button>
                <button type="button" class="tb-btn" data-cmd="justifyCenter" title="Align Center">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="3" y1="6" x2="21" y2="6"/><line x1="6" y1="12" x2="18" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/></svg>
                </button>
                <button type="button" class="tb-btn" data-cmd="justifyRight" title="Align Right">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="3" y1="6" x2="21" y2="6"/><line x1="9" y1="12" x2="21" y2="12"/><line x1="6" y1="18" x2="21" y2="18"/></svg>
                </button>
              </div>
              <div class="tb-sep"></div>
              <div class="tb-group">
                <button type="button" class="tb-btn" data-cmd="insertUnorderedList" title="Bullet List (•)">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="9" y1="6" x2="20" y2="6"/><line x1="9" y1="12" x2="20" y2="12"/><line x1="9" y1="18" x2="20" y2="18"/><line x1="4" y1="6" x2="4.01" y2="6"/><line x1="4" y1="12" x2="4.01" y2="12"/><line x1="4" y1="18" x2="4.01" y2="18"/></svg>
                </button>
                <button type="button" class="tb-btn" data-cmd="insertOrderedList" title="Numbered List (1, 2, 3)">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="10" y1="6" x2="21" y2="6"/><line x1="10" y1="12" x2="21" y2="12"/><line x1="10" y1="18" x2="21" y2="18"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/></svg>
                </button>
                <button type="button" class="tb-btn" data-cmd="formatBlock" data-val="blockquote" title="Quote Block">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 21c3 0 7-1 7-8V5c0-1.25-.756-2.017-2-2H4c-1.25 0-2 .75-2 1.972V11c0 1.25.75 2 2 2 1 0 1 0 1 1v1c0 1-1 2-2 2s-1 .008-1 1.031V20c0 1 0 1 1 1z"/><path d="M15 21c3 0 7-1 7-8V5c0-1.25-.757-2.017-2-2h-4c-1.25 0-2 .75-2 1.972V11c0 1.25.75 2 2 2 1 0 1 0 1 1v1c0 1-1 2-2 2s-1 .008-1 1.031V20c0 1 0 1 1 1z"/></svg>
                </button>
                <button type="button" class="tb-btn" data-cmd="insertHorizontalRule" title="Horizontal Divider Line">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="2" y1="12" x2="22" y2="12"/></svg>
                </button>
              </div>
              <div class="tb-sep"></div>
              <!-- Insert Image Button -->
              <div class="tb-group">
                <button type="button" class="tb-btn tb-btn-img" id="tbInsertImgBtn" title="Insert image between paragraphs">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                  <span>Insert Image</span>
                </button>
              </div>
              <div class="tb-sep"></div>
              <div class="tb-group tb-group-history">
                <button type="button" class="tb-btn" data-cmd="undo" title="Undo (Ctrl+Z)">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/></svg>
                </button>
                <button type="button" class="tb-btn" data-cmd="redo" title="Redo (Ctrl+Y)">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 7v6h-6"/><path d="M3 17a9 9 0 0 1 9-9 9 9 0 0 1 6 2.3l3 2.7"/></svg>
                </button>
                <button type="button" class="tb-btn" data-cmd="removeFormat" title="Clear Formatting">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><path d="M4 6h16M10 6v10"/></svg>
                </button>
              </div>
            </div>

            <!-- ContentEditable Canvas -->
            <div id="wk-editor" class="editor-surface" contenteditable="true" role="textbox" aria-multiline="true" spellcheck="true" placeholder="Start typing your writing here... Use the toolbar above to format headings, style text, and click 'Insert Image' to add photos between paragraphs."><?php
              $initial_content = field('content', 500000);
              if (!empty($initial_content)) {
                if (function_exists('awis_is_html') && awis_is_html($initial_content)) {
                  echo function_exists('awis_clean_html') ? awis_clean_html($initial_content) : $initial_content;
                } else {
                  $paras = preg_split('/\n\s*\n/', trim($initial_content));
                  foreach ($paras as $p) {
                    echo '<p>' . nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8')) . '</p>';
                  }
                }
              }
            ?></div>

            <!-- Hidden Real Form Textarea for POST submission -->
            <textarea id="wk-content" name="content" style="display:none"><?= htmlspecialchars(field('content', 500000), ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>

          <!-- Hidden File Input for Image Upload via Toolbar -->
          <input type="file" id="inlineImgPicker" accept="image/jpeg,image/png,image/gif,image/webp" style="display:none">

          <div class="content-meta-bar" style="display:flex;justify-content:space-between;align-items:center;margin-top:8px;flex-wrap:wrap;gap:8px">
            <small class="field-hint" style="margin:0;color:var(--mute);font-size:12px">
              Press <kbd style="background:#eee;border:1px solid #ccc;padding:1px 5px;border-radius:4px;font-size:.8rem">Enter</kbd> for a new paragraph. Click below any quote to continue writing.
            </small>
            <div class="content-counter" id="contentCounter" style="font-size:12px;color:var(--mute);font-weight:600">
              <span id="charCount">0</span> chars · <span id="wordCount">0</span> words · <span id="imgCount">0</span> images (min. 30 chars required)
            </div>
          </div>
        </div>

        <div class="field" style="margin-bottom:28px">
          <label for="n-img">Cover image <small>(optional · JPG, PNG, GIF, WebP · max 5 MB)</small></label>
          <input id="n-img" name="image" type="file" accept="image/jpeg,image/png,image/gif,image/webp">
        </div>

        <button class="btn" type="submit" style="width:100%;padding:14px;font:700 1rem var(--display)">Submit work to admin</button>
      </form>

      <!-- Inline Image Insertion Modal -->
      <div id="editorImageModal" class="editor-img-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="imgModalTitle">
        <div class="editor-img-modal-card">
          <div class="eim-header">
            <div class="eim-icon">🖼️</div>
            <div>
              <h3 id="imgModalTitle" style="font:800 1.35rem var(--display);margin:0 0 2px">Insert Image in Article</h3>
              <span style="font-size:.85rem;color:var(--mute)">Add a photo or diagram between your paragraphs</span>
            </div>
            <button type="button" class="sub-modal-close" id="closeImgModalBtn" aria-label="Close dialog" style="margin-left:auto;background:none;border:none;cursor:pointer;font-size:1.2rem;color:var(--mute)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
          </div>

          <div class="eim-body">
            <!-- Tabs: Upload / URL -->
            <div class="eim-tabs">
              <button type="button" class="eim-tab active" id="eimTabUpload">Upload from Computer</button>
              <button type="button" class="eim-tab" id="eimTabUrl">Web Image Link</button>
            </div>

            <!-- Tab 1: Upload from Computer -->
            <div class="eim-pane active" id="eimPaneUpload">
              <div class="eim-dropzone" id="eimDropzone">
                <div class="eim-dropzone-icon" id="eimDropIcon">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                </div>
                <strong class="eim-dropzone-title" id="eimDropTitle">Choose an image from your computer or drag &amp; drop here</strong>
                <span class="eim-dropzone-sub" id="eimDropSub">JPG, PNG, GIF, WebP · Max 2 MB</span>
                <button type="button" class="btn line" id="eimBrowseBtn" style="margin-top:6px;padding:8px 18px;font-size:.88rem">Browse Computer Files</button>
                <div id="eimUploadStatus" style="display:none;margin-top:10px;font-weight:700;font-size:.9rem"></div>
              </div>
              <div id="eimUploadPreviewWrap" style="display:none;margin-top:14px;align-items:center;gap:12px;padding:12px;background:#f8f9fa;border:1.5px solid var(--line);border-radius:12px">
                <img id="eimUploadPreviewImg" src="" style="width:70px;height:70px;object-fit:cover;border-radius:8px;border:1px solid var(--ink);flex:none">
                <div style="flex:1;min-width:0">
                  <b id="eimUploadPreviewName" style="font-size:.9rem;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"></b>
                  <span style="font-size:.82rem;color:#0a7040;font-weight:700">✓ Image ready to insert</span>
                </div>
              </div>
            </div>

            <!-- Tab 2: URL -->
            <div class="eim-pane" id="eimPaneUrl" style="display:none">
              <div class="field" style="margin-bottom:14px">
                <label for="eimUrlInput" style="font-size:.88rem">Image Web URL</label>
                <input type="url" id="eimUrlInput" placeholder="https://example.com/photo.jpg" style="width:100%;padding:12px 14px;border:2px solid var(--ink);border-radius:12px">
              </div>
            </div>

            <!-- Options: Caption & Alignment -->
            <div class="field" style="margin-top:16px">
              <label for="eimCaptionInput" style="font-size:.88rem">Image Caption <small style="color:var(--mute)">(optional, displays below the image)</small></label>
              <input type="text" id="eimCaptionInput" placeholder="e.g. Students in the campus library" style="width:100%;padding:10px 14px;border:2px solid var(--ink);border-radius:12px">
            </div>

            <div class="field" style="margin-top:14px">
              <label style="font-size:.88rem">Image Placement / Alignment</label>
              <div class="eim-align-options">
                <label class="eim-align-opt">
                  <input type="radio" name="eim_align" value="center" checked>
                  <span>Full width</span>
                </label>
                <label class="eim-align-opt">
                  <input type="radio" name="eim_align" value="left">
                  <span>Float Left</span>
                </label>
                <label class="eim-align-opt">
                  <input type="radio" name="eim_align" value="right">
                  <span>Float Right</span>
                </label>
              </div>
            </div>
          </div>

          <div class="eim-footer">
            <button type="button" class="btn line" id="eimCancelBtn">Cancel</button>
            <button type="button" class="btn" id="eimConfirmInsertBtn" style="padding:10px 24px">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
              Insert into Article
            </button>
          </div>
        </div>
      </div>

      <script>
      (function() {
        const regInput = document.getElementById('n-reg');
        const verifyBtn = document.getElementById('btn-verify-reg');
        const statusBox = document.getElementById('reg-status-box');
        const indicator = document.getElementById('reg-verifying-indicator');
        const submitForm = document.getElementById('coord-submit-form');

        // Editor elements
        const textContent = document.getElementById('wk-content');
        const editorEl = document.getElementById('wk-editor');
        const toolbar = document.getElementById('editorToolbar');
        const charCountEl = document.getElementById('charCount');
        const wordCountEl = document.getElementById('wordCount');
        const imgCountEl = document.getElementById('imgCount');
        const contentCounter = document.getElementById('contentCounter');
        const editorContainer = document.getElementById('awisEditorContainer');

        // Image modal elements
        const inlineImgModal = document.getElementById('editorImageModal');
        const closeImgModalBtn = document.getElementById('closeImgModalBtn');
        const cancelImgModalBtn = document.getElementById('eimCancelBtn');
        const confirmInsertImgBtn = document.getElementById('eimConfirmInsertBtn');
        const tbInsertImgBtn = document.getElementById('tbInsertImgBtn');
        const eimTabUpload = document.getElementById('eimTabUpload');
        const eimTabUrl = document.getElementById('eimTabUrl');
        const eimPaneUpload = document.getElementById('eimPaneUpload');
        const eimPaneUrl = document.getElementById('eimPaneUrl');
        const eimDropzone = document.getElementById('eimDropzone');
        const eimBrowseBtn = document.getElementById('eimBrowseBtn');
        const inlineImgPicker = document.getElementById('inlineImgPicker');
        const eimUploadStatus = document.getElementById('eimUploadStatus');
        const eimUploadPreviewWrap = document.getElementById('eimUploadPreviewWrap');
        const eimUploadPreviewImg = document.getElementById('eimUploadPreviewImg');
        const eimUploadPreviewName = document.getElementById('eimUploadPreviewName');
        const eimUrlInput = document.getElementById('eimUrlInput');
        const eimCaptionInput = document.getElementById('eimCaptionInput');

        let activeUploadedUrl = '';
        let savedSelectionRange = null;

        function escapeHtml(str) {
          if (!str) return '';
          return String(str).replace(/[&<>"']/g, function(m) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
          });
        }

        // ── Editor sync & count ────────────────────────────────────────────────
        function syncEditorToTextarea() {
          if (!editorEl || !textContent) return;
          const cleanText = (editorEl.innerText || editorEl.textContent || '').replace(/[\u200B-\u200D\uFEFF\u00A0\s]+/g, ' ').trim();
          const hasImg = editorEl.querySelector('img') !== null;
          if (!cleanText && !hasImg) {
            textContent.value = '';
          } else {
            const clone = editorEl.cloneNode(true);
            clone.querySelectorAll('.img-inline-tools').forEach(el => el.remove());
            textContent.value = clone.innerHTML;
          }
          updateContentCounter();
        }

        function updateContentCounter() {
          if (!editorEl) return;
          const text = (editorEl.innerText || editorEl.textContent || '').replace(/[\u00a0\s]+/g, ' ').trim();
          const chars = text.length;
          const words = text ? text.split(/\s+/).length : 0;
          const imgs = editorEl.querySelectorAll('img').length;

          if (charCountEl) charCountEl.textContent = chars;
          if (wordCountEl) wordCountEl.textContent = words;
          if (imgCountEl) imgCountEl.textContent = imgs;

          if (contentCounter) {
            if (chars >= 30 || (imgs > 0 && chars >= 10)) {
              contentCounter.style.color = '#16a34a';
            } else {
              contentCounter.style.color = (chars > 0 || imgs > 0) ? '#dc2626' : 'var(--mute)';
            }
          }
        }

        function saveEditorSelection() {
          const sel = window.getSelection();
          if (sel && sel.rangeCount > 0) {
            const range = sel.getRangeAt(0);
            if (editorEl && editorEl.contains(range.commonAncestorContainer)) {
              savedSelectionRange = range.cloneRange();
              return;
            }
          }
          savedSelectionRange = null;
        }

        function insertHtmlAtCaret(html) {
          if (!editorEl) return;
          editorEl.focus();
          const sel = window.getSelection();
          let range;
          if (savedSelectionRange && editorEl.contains(savedSelectionRange.commonAncestorContainer)) {
            range = savedSelectionRange;
            sel.removeAllRanges();
            sel.addRange(range);
          } else if (sel && sel.rangeCount > 0 && editorEl.contains(sel.getRangeAt(0).commonAncestorContainer)) {
            range = sel.getRangeAt(0);
          } else {
            range = document.createRange();
            range.selectNodeContents(editorEl);
            range.collapse(false);
            sel.removeAllRanges();
            sel.addRange(range);
          }

          range.deleteContents();
          const el = document.createElement('div');
          el.innerHTML = html;
          const frag = document.createDocumentFragment();
          let node, lastNode;
          while ((node = el.firstChild)) {
            lastNode = frag.appendChild(node);
          }
          range.insertNode(frag);
          if (lastNode) {
            range = range.cloneRange();
            range.setStartAfter(lastNode);
            range.collapse(true);
            sel.removeAllRanges();
            sel.addRange(range);
          }
          syncEditorToTextarea();
        }

        function generateImageHtml(imgUrl, captionText, align) {
          const alignClass = align === 'left' ? 'align-left' : (align === 'right' ? 'align-right' : 'align-center');
          const safeCaption = captionText ? escapeHtml(captionText.trim()) : '';
          let fig = `<figure class="article-inline-img ${alignClass}" contenteditable="false">`;
          fig += `<img src="${escapeHtml(imgUrl)}" alt="${safeCaption || 'Article Illustration'}">`;
          if (safeCaption) {
            fig += `<figcaption>${safeCaption}</figcaption>`;
          }
          fig += `<div class="img-inline-tools"><button type="button" class="btn-img-tool btn-img-del" title="Remove image">✕</button></div>`;
          fig += `</figure><p><br></p>`;
          return fig;
        }

        try {
          document.execCommand('defaultParagraphSeparator', false, 'p');
        } catch (err) {}

        function applyToolbarCommand(cmd, val) {
          if (!editorEl) return;
          editorEl.focus();

          if (savedSelectionRange) {
            const sel = window.getSelection();
            if (!sel.rangeCount || !editorEl.contains(sel.anchorNode)) {
              sel.removeAllRanges();
              sel.addRange(savedSelectionRange);
            }
          }

          if (cmd === 'formatBlock') {
            const tag = (val || 'p').toLowerCase();
            const sel = window.getSelection();
            let insideBq = null;
            if (sel && sel.anchorNode && editorEl.contains(sel.anchorNode)) {
              let n = sel.anchorNode;
              while (n && n !== editorEl) {
                if (n.nodeName === 'BLOCKQUOTE') { insideBq = n; break; }
                n = n.parentNode;
              }
            }

            if (tag === 'blockquote' && insideBq) {
              const p = document.createElement('p');
              p.innerHTML = insideBq.innerHTML || '<br>';
              insideBq.parentNode.replaceChild(p, insideBq);
              const r = document.createRange();
              r.selectNodeContents(p);
              r.collapse(false);
              sel.removeAllRanges();
              sel.addRange(r);
              syncEditorToTextarea();
              updateToolbarActiveState();
              return;
            }

            if (tag === 'p' && insideBq) {
              const p = document.createElement('p');
              p.innerHTML = insideBq.innerHTML || '<br>';
              insideBq.parentNode.replaceChild(p, insideBq);
              const r = document.createRange();
              r.selectNodeContents(p);
              r.collapse(false);
              sel.removeAllRanges();
              sel.addRange(r);
              syncEditorToTextarea();
              updateToolbarActiveState();
              return;
            }

            let ok = false;
            try {
              ok = document.execCommand('formatBlock', false, '<' + tag + '>');
            } catch (err) { ok = false; }
            if (!ok) {
              try {
                ok = document.execCommand('formatBlock', false, tag);
              } catch (err) { ok = false; }
            }

            if (!ok && tag === 'p') {
              if (sel && sel.anchorNode) {
                let block = sel.anchorNode;
                while (block && block !== editorEl && !/^(H1|H2|H3|H4|P|DIV|BLOCKQUOTE|LI)$/i.test(block.nodeName)) {
                  block = block.parentNode;
                }
                if (block && block !== editorEl && block.nodeName !== 'P') {
                  const p = document.createElement('p');
                  p.innerHTML = block.innerHTML || '<br>';
                  block.parentNode.replaceChild(p, block);
                  const r = document.createRange();
                  r.selectNodeContents(p);
                  r.collapse(false);
                  sel.removeAllRanges();
                  sel.addRange(r);
                }
              }
            }
          } else if (cmd === 'insertUnorderedList' || cmd === 'insertOrderedList') {
            const sel = window.getSelection();
            if (sel && sel.anchorNode && editorEl.contains(sel.anchorNode)) {
              let blk = sel.anchorNode;
              while (blk && blk !== editorEl && !/^(H1|H2|H3|H4|H5|H6)$/i.test(blk.nodeName)) {
                blk = blk.parentNode;
              }
              if (blk && blk !== editorEl && /^H[1-6]$/i.test(blk.nodeName)) {
                try { document.execCommand('formatBlock', false, '<p>'); } catch (err) {}
              }
            }
            document.execCommand(cmd, false, val);
            editorEl.querySelectorAll('li h1, li h2, li h3, li h4, li h5, li h6').forEach(h => {
              const frag = document.createDocumentFragment();
              while (h.firstChild) frag.appendChild(h.firstChild);
              h.parentNode.replaceChild(frag, h);
            });
          } else {
            document.execCommand(cmd, false, val);
          }
          syncEditorToTextarea();
          updateToolbarActiveState();
        }

        function updateToolbarActiveState() {
          if (!toolbar) return;
          let curBlock = '';
          const sel = window.getSelection();
          if (sel && sel.anchorNode && editorEl && editorEl.contains(sel.anchorNode)) {
            let n = sel.anchorNode;
            while (n && n !== editorEl) {
              if (/^(BLOCKQUOTE|H2|H3|H1|P)$/i.test(n.nodeName)) {
                curBlock = n.nodeName.toLowerCase();
                break;
              }
              n = n.parentNode;
            }
          }
          if (!curBlock) {
            try {
              curBlock = (document.queryCommandValue('formatBlock') || '').toLowerCase().replace(/[<>]/g, '');
            } catch (e) {}
          }

          const isBold = document.queryCommandState ? document.queryCommandState('bold') : false;
          const isItalic = document.queryCommandState ? document.queryCommandState('italic') : false;
          const isUnderline = document.queryCommandState ? document.queryCommandState('underline') : false;
          const isStrike = document.queryCommandState ? document.queryCommandState('strikeThrough') : false;
          const isUL = document.queryCommandState ? document.queryCommandState('insertUnorderedList') : false;
          const isOL = document.queryCommandState ? document.queryCommandState('insertOrderedList') : false;

          toolbar.querySelectorAll('.tb-btn[data-cmd="formatBlock"]').forEach(btn => {
            const v = (btn.getAttribute('data-val') || '').toLowerCase();
            btn.classList.toggle('active', v === curBlock || (v === 'p' && (curBlock === 'p' || curBlock === 'div' || !curBlock)));
          });

          const boldBtn = toolbar.querySelector('.tb-btn[data-cmd="bold"]');
          if (boldBtn) boldBtn.classList.toggle('active', isBold);

          const italicBtn = toolbar.querySelector('.tb-btn[data-cmd="italic"]');
          if (italicBtn) italicBtn.classList.toggle('active', isItalic);

          const uBtn = toolbar.querySelector('.tb-btn[data-cmd="underline"]');
          if (uBtn) uBtn.classList.toggle('active', isUnderline);

          const sBtn = toolbar.querySelector('.tb-btn[data-cmd="strikeThrough"]');
          if (sBtn) sBtn.classList.toggle('active', isStrike);

          const ulBtn = toolbar.querySelector('.tb-btn[data-cmd="insertUnorderedList"]');
          if (ulBtn) ulBtn.classList.toggle('active', isUL);

          const olBtn = toolbar.querySelector('.tb-btn[data-cmd="insertOrderedList"]');
          if (olBtn) olBtn.classList.toggle('active', isOL);

          const isLeft = document.queryCommandState ? document.queryCommandState('justifyLeft') : false;
          const isCenter = document.queryCommandState ? document.queryCommandState('justifyCenter') : false;
          const isRight = document.queryCommandState ? document.queryCommandState('justifyRight') : false;

          const jlBtn = toolbar.querySelector('.tb-btn[data-cmd="justifyLeft"]');
          if (jlBtn) jlBtn.classList.toggle('active', isLeft);
          const jcBtn = toolbar.querySelector('.tb-btn[data-cmd="justifyCenter"]');
          if (jcBtn) jcBtn.classList.toggle('active', isCenter);
          const jrBtn = toolbar.querySelector('.tb-btn[data-cmd="justifyRight"]');
          if (jrBtn) jrBtn.classList.toggle('active', isRight);

          const fontSizeSel = document.getElementById('tbFontSize');
          if (fontSizeSel) {
            let curSize = '';
            if (sel && sel.anchorNode && editorEl && editorEl.contains(sel.anchorNode)) {
              let node = sel.anchorNode.nodeType === 3 ? sel.anchorNode.parentNode : sel.anchorNode;
              while (node && node !== editorEl) {
                if (node.style && node.style.fontSize) {
                  curSize = node.style.fontSize.toLowerCase();
                  break;
                }
                node = node.parentNode;
              }
            }
            const hasOpt = Array.from(fontSizeSel.options).some(o => o.value === curSize);
            fontSizeSel.value = hasOpt ? curSize : '';
          }
        }

        function applyFontSize(sizeVal) {
          if (!editorEl) return;
          editorEl.focus();
          const sel = window.getSelection();
          if (savedSelectionRange && editorEl.contains(savedSelectionRange.commonAncestorContainer)) {
            sel.removeAllRanges();
            sel.addRange(savedSelectionRange);
          }
          if (!sizeVal) {
            if (sel && sel.rangeCount) {
              let node = sel.anchorNode && sel.anchorNode.nodeType === 3 ? sel.anchorNode.parentNode : sel.anchorNode;
              while (node && node !== editorEl) {
                if (node.nodeName === 'SPAN' && node.style && node.style.fontSize) {
                  node.style.fontSize = '';
                  if (!node.getAttribute('style')) node.removeAttribute('style');
                }
                node = node.parentNode;
              }
            }
            syncEditorToTextarea();
            updateToolbarActiveState();
            return;
          }
          if (sel && sel.rangeCount && sel.getRangeAt(0).collapsed) {
            const span = document.createElement('span');
            span.style.fontSize = sizeVal;
            const zwsp = document.createTextNode('\u200B');
            span.appendChild(zwsp);
            const r = sel.getRangeAt(0);
            r.insertNode(span);
            const nr = document.createRange();
            nr.setStart(zwsp, 1);
            nr.collapse(true);
            sel.removeAllRanges();
            sel.addRange(nr);
          } else {
            document.execCommand('fontSize', false, '7');
            editorEl.querySelectorAll('font[size="7"]').forEach(fontEl => {
              const span = document.createElement('span');
              span.style.fontSize = sizeVal;
              span.innerHTML = fontEl.innerHTML;
              fontEl.parentNode.replaceChild(span, fontEl);
            });
          }
          syncEditorToTextarea();
          updateToolbarActiveState();
        }

        // Initialize editor content from textarea or defaults
        if (editorEl && textContent) {
          const rawVal = textContent.value;
          if (rawVal && rawVal.trim()) {
            if (rawVal.indexOf('<p') !== -1 || rawVal.indexOf('<img') !== -1 || rawVal.indexOf('<figure') !== -1 || rawVal.indexOf('<h2') !== -1 || rawVal.indexOf('<ul') !== -1 || rawVal.indexOf('<div') !== -1) {
              editorEl.innerHTML = rawVal;
            } else {
              const paras = rawVal.split(/\n\s*\n/);
              editorEl.innerHTML = paras.map(p => '<p>' + escapeHtml(p).replace(/\n/g, '<br>') + '</p>').join('');
            }
          } else if (editorEl.innerHTML && editorEl.innerHTML.trim() && editorEl.innerHTML !== '<p><br></p>') {
            syncEditorToTextarea();
          } else {
            editorEl.innerHTML = '<p><br></p>';
          }

          editorEl.querySelectorAll('figure.article-inline-img').forEach(fig => {
            if (!fig.querySelector('.img-inline-tools')) {
              const tools = document.createElement('div');
              tools.className = 'img-inline-tools';
              tools.innerHTML = '<button type="button" class="btn-img-tool btn-img-del" title="Remove image">✕</button>';
              fig.appendChild(tools);
            }
          });
          syncEditorToTextarea();
          updateContentCounter();
          updateToolbarActiveState();
        }

        if (toolbar) {
          toolbar.addEventListener('mousedown', function(e) {
            if (e.target.closest('.tb-select')) {
              saveEditorSelection();
              return;
            }
            if (e.target.closest('.tb-btn')) {
              e.preventDefault();
              saveEditorSelection();
            }
          });

          const fontSizeSel = document.getElementById('tbFontSize');
          if (fontSizeSel) {
            fontSizeSel.addEventListener('change', function() {
              applyFontSize(this.value);
            });
          }

          toolbar.addEventListener('click', function(e) {
            const btn = e.target.closest('.tb-btn');
            if (!btn || btn.id === 'tbInsertImgBtn') return;
            const cmd = btn.getAttribute('data-cmd');
            const val = btn.getAttribute('data-val') || null;
            if (!cmd) return;
            e.preventDefault();
            applyToolbarCommand(cmd, val);
          });
        }

        if (editorEl) {
          editorEl.addEventListener('click', function(e) {
            const delBtn = e.target.closest('.btn-img-del');
            if (delBtn) {
              e.preventDefault();
              const fig = delBtn.closest('.article-inline-img');
              if (fig) {
                fig.remove();
                syncEditorToTextarea();
              }
            }
          });

          editorEl.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.metaKey) {
              const sel = window.getSelection();
              if (!sel || !sel.rangeCount) return;
              let inSpecial = false;
              let checkNode = sel.anchorNode;
              while (checkNode && checkNode !== editorEl) {
                if (/^(LI|UL|OL|H1|H2|H3|H4|H5|H6|BLOCKQUOTE)$/i.test(checkNode.nodeName)) {
                  inSpecial = true;
                  break;
                }
                checkNode = checkNode.parentNode;
              }
              if (!inSpecial) {
                e.preventDefault();
                let inserted = false;
                try {
                  inserted = document.execCommand('insertLineBreak', false, null);
                } catch (err) { inserted = false; }
                if (!inserted) {
                  const range = sel.getRangeAt(0);
                  range.deleteContents();
                  const br = document.createElement('br');
                  range.insertNode(br);
                  const nr = document.createRange();
                  nr.setStartAfter(br);
                  nr.collapse(true);
                  sel.removeAllRanges();
                  sel.addRange(nr);
                }
                syncEditorToTextarea();
                updateToolbarActiveState();
              }
            }
          });

          editorEl.addEventListener('input', function() {
            syncEditorToTextarea();
            updateToolbarActiveState();
          });

          editorEl.addEventListener('paste', function() {
            setTimeout(function() {
              syncEditorToTextarea();
              updateToolbarActiveState();
            }, 0);
          });

          editorEl.addEventListener('blur', function() {
            syncEditorToTextarea();
          });

          editorEl.addEventListener('keyup', function() {
            saveEditorSelection();
            updateToolbarActiveState();
          });

          editorEl.addEventListener('mouseup', function() {
            saveEditorSelection();
            updateToolbarActiveState();
          });
        }

        // Image Insertion Modal handlers
        function resetEimDropzone() {
          if (eimDropzone) eimDropzone.classList.remove('is-error', 'is-success', 'is-dragover');
          const eimDropIcon = document.getElementById('eimDropIcon');
          const eimDropTitle = document.getElementById('eimDropTitle');
          const eimDropSub = document.getElementById('eimDropSub');
          if (eimDropIcon) {
            eimDropIcon.innerHTML = '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>';
          }
          if (eimDropTitle) {
            eimDropTitle.textContent = 'Choose an image from your computer or drag & drop here';
          }
          if (eimDropSub) {
            eimDropSub.textContent = 'JPG, PNG, GIF, WebP · Max 2 MB';
          }
        }

        function openImageModal() {
          saveEditorSelection();
          activeUploadedUrl = '';
          resetEimDropzone();
          if (eimUrlInput) eimUrlInput.value = '';
          if (eimCaptionInput) eimCaptionInput.value = '';
          if (eimUploadStatus) {
            eimUploadStatus.style.display = 'none';
            eimUploadStatus.textContent = '';
          }
          if (eimUploadPreviewWrap) eimUploadPreviewWrap.style.display = 'none';
          if (inlineImgPicker) inlineImgPicker.value = '';

          if (eimTabUpload && eimTabUrl && eimPaneUpload && eimPaneUrl) {
            eimTabUpload.classList.add('active');
            eimTabUrl.classList.remove('active');
            eimPaneUpload.style.display = 'block';
            eimPaneUrl.style.display = 'none';
          }

          if (inlineImgModal) {
            inlineImgModal.classList.add('is-open');
            inlineImgModal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('sub-modal-open');
          }
        }

        function closeImageModal() {
          if (inlineImgModal) {
            inlineImgModal.classList.remove('is-open');
            inlineImgModal.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('sub-modal-open');
          }
        }

        if (tbInsertImgBtn) tbInsertImgBtn.addEventListener('click', openImageModal);
        if (closeImgModalBtn) closeImgModalBtn.addEventListener('click', closeImageModal);
        if (cancelImgModalBtn) cancelImgModalBtn.addEventListener('click', closeImageModal);
        if (inlineImgModal) {
          inlineImgModal.addEventListener('click', function(e) {
            if (e.target === inlineImgModal) closeImageModal();
          });
        }

        if (eimTabUpload && eimTabUrl && eimPaneUpload && eimPaneUrl) {
          eimTabUpload.addEventListener('click', function() {
            eimTabUpload.classList.add('active');
            eimTabUrl.classList.remove('active');
            eimPaneUpload.style.display = 'block';
            eimPaneUrl.style.display = 'none';
          });
          eimTabUrl.addEventListener('click', function() {
            eimTabUrl.classList.add('active');
            eimTabUpload.classList.remove('active');
            eimPaneUrl.style.display = 'block';
            eimPaneUpload.style.display = 'none';
          });
        }

        function uploadImageFile(file) {
          if (!file) return;
          if (!file.type.match(/^image\/(jpeg|png|gif|webp)$/)) {
            if (eimDropzone) {
              eimDropzone.classList.remove('is-success');
              eimDropzone.classList.add('is-error');
            }
            if (eimUploadStatus) {
              eimUploadStatus.style.display = 'block';
              eimUploadStatus.style.color = '#dc2626';
              eimUploadStatus.textContent = '⚠️ Only JPG, PNG, GIF, or WebP images are allowed.';
            }
            if (inlineImgPicker) inlineImgPicker.value = '';
            return;
          }
          if (file.size > 2 * 1024 * 1024) {
            const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
            if (eimDropzone) {
              eimDropzone.classList.remove('is-success');
              eimDropzone.classList.add('is-error');
            }
            if (eimUploadStatus) {
              eimUploadStatus.style.display = 'block';
              eimUploadStatus.style.color = '#dc2626';
              eimUploadStatus.textContent = '⚠️ Image size is ' + sizeMB + ' MB (maximum allowed is 2 MB).';
            }
            if (eimUploadPreviewWrap) eimUploadPreviewWrap.style.display = 'none';
            if (inlineImgPicker) inlineImgPicker.value = '';
            return;
          }

          if (eimDropzone) {
            eimDropzone.classList.remove('is-error');
            eimDropzone.classList.add('is-success');
          }
          const sizeStr = file.size > 1024 * 1024
            ? (file.size / (1024 * 1024)).toFixed(2) + ' MB'
            : Math.round(file.size / 1024) + ' KB';
          const eimDropTitle = document.getElementById('eimDropTitle');
          const eimDropSub = document.getElementById('eimDropSub');
          if (eimDropTitle) eimDropTitle.textContent = file.name + ' (' + sizeStr + ')';
          if (eimDropSub) eimDropSub.textContent = '✓ Ready to insert.';

          if (eimUploadStatus) {
            eimUploadStatus.style.display = 'block';
            eimUploadStatus.style.color = '#3a86ff';
            eimUploadStatus.textContent = 'Uploading image...';
          }

          const csrfEl = document.querySelector('input[name="csrf"]');
          const csrfToken = csrfEl ? csrfEl.value : '';

          const formData = new FormData();
          formData.append('action', 'upload_editor_image');
          formData.append('csrf', csrfToken);
          formData.append('inline_image', file);

          fetch('<?= e($_sr) ?>/review', {
            method: 'POST',
            body: formData
          })
          .then(r => r.json())
          .then(data => {
            if (data && data.ok && data.url) {
              activeUploadedUrl = data.url;
              if (eimUploadStatus) {
                eimUploadStatus.style.color = '#0a7040';
                eimUploadStatus.textContent = '✓ Upload complete!';
              }
              if (eimUploadPreviewWrap && eimUploadPreviewImg && eimUploadPreviewName) {
                eimUploadPreviewImg.src = data.url;
                eimUploadPreviewName.textContent = file.name;
                eimUploadPreviewWrap.style.display = 'flex';
              }
            } else {
              if (eimUploadStatus) {
                eimUploadStatus.style.color = '#c0392b';
                eimUploadStatus.textContent = (data && data.error) || 'Upload failed.';
              }
            }
          })
          .catch(err => {
            if (eimUploadStatus) {
              eimUploadStatus.style.color = '#c0392b';
              eimUploadStatus.textContent = 'Connection error while uploading.';
            }
          });
        }

        if (eimBrowseBtn && inlineImgPicker) {
          eimBrowseBtn.addEventListener('click', () => inlineImgPicker.click());
        }
        if (eimDropzone && inlineImgPicker) {
          eimDropzone.addEventListener('click', function(e) {
            if (e.target !== eimBrowseBtn) inlineImgPicker.click();
          });
          ['dragenter', 'dragover'].forEach(name => {
            eimDropzone.addEventListener(name, function(e) {
              e.preventDefault();
              e.stopPropagation();
              eimDropzone.classList.add('is-dragover');
            });
          });
          ['dragleave', 'drop'].forEach(name => {
            eimDropzone.addEventListener(name, function(e) {
              e.preventDefault();
              e.stopPropagation();
              eimDropzone.classList.remove('is-dragover');
            });
          });
          eimDropzone.addEventListener('drop', function(e) {
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
              uploadImageFile(e.dataTransfer.files[0]);
            }
          });
        }
        if (inlineImgPicker) {
          inlineImgPicker.addEventListener('change', function() {
            if (this.files && this.files[0]) {
              uploadImageFile(this.files[0]);
            }
          });
        }

        if (confirmInsertImgBtn) {
          confirmInsertImgBtn.addEventListener('click', function() {
            const isUrlTab = eimTabUrl && eimTabUrl.classList.contains('active');
            let finalImgUrl = isUrlTab ? (eimUrlInput ? eimUrlInput.value.trim() : '') : activeUploadedUrl;

            if (!finalImgUrl) {
              alert('Please choose an image file to upload or enter an image web URL.');
              return;
            }

            const caption = eimCaptionInput ? eimCaptionInput.value.trim() : '';
            const alignRadio = document.querySelector('input[name="eim_align"]:checked');
            const align = alignRadio ? alignRadio.value : 'center';

            const figHtml = generateImageHtml(finalImgUrl, caption, align);
            insertHtmlAtCaret(figHtml);
            closeImageModal();
          });
        }

        // ── Student verification logic ─────────────────────────────────────────
        if (!regInput || !verifyBtn || !statusBox) return;

        let lastCheckedReg = regInput.value.trim().toUpperCase();
        let isVerified = <?= (!empty($stu_check) && !empty($stu_check['found']) && (empty($inst_code) || $inst_code === '0' || trim((string)($stu_check['institution_code'] ?? '')) === trim((string)$inst_code))) ? 'true' : 'false' ?>;

        function setStatus(html) {
          statusBox.style.display = 'block';
          statusBox.innerHTML = html;
        }

        function clearStatus() {
          statusBox.style.display = 'none';
          statusBox.innerHTML = '';
        }

        async function verifyStudent(manualTrigger) {
          const rawVal = regInput.value.trim().toUpperCase();
          regInput.value = rawVal;

          if (!rawVal) {
            if (manualTrigger) {
              setStatus(`
                <div style="display:flex;align-items:center;gap:10px;background:#fef2f2;border:1.5px solid #fecaca;border-radius:14px;padding:12px 16px;color:#991b1b;font-size:13px;animation:fadeIn .25s ease">
                  <span style="font-weight:700;font-size:16px">!</span>
                  <span>Please enter a student register number.</span>
                </div>
              `);
            } else {
              clearStatus();
            }
            isVerified = false;
            return false;
          }

          if (rawVal === lastCheckedReg && isVerified && statusBox.children.length > 0) {
            return true;
          }

          verifyBtn.disabled = true;
          verifyBtn.textContent = 'Checking...';
          if (indicator) indicator.style.display = 'inline-flex';

          try {
            const url = '<?= e($_sr) ?>/review?ajax_verify_student=1&reg=' + encodeURIComponent(rawVal);
            const res = await fetch(url);
            const data = await res.json();

            lastCheckedReg = rawVal;

            if (data.ok && data.student) {
              const s = data.student;
              isVerified = true;
              setStatus(`
                <div class="reg-card-verified" style="display:flex;align-items:center;gap:14px;background:#f0fdf4;border:1.5px solid #86efac;border-radius:16px;padding:14px 18px;animation:fadeIn .25s ease">
                  <div style="width:36px;height:36px;border-radius:50%;background:#16a34a;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:17px;flex:none">✓</div>
                  <div style="flex:1">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                      <strong style="color:#15803d;font-size:15px">${escapeHtml(s.name)}</strong>
                      <span style="background:#dcfce7;color:#166534;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;padding:2px 8px;border-radius:999px">Verified in ERP</span>
                    </div>
                    <div style="font-size:13px;color:#166534;margin-top:3px">
                      <span>Reg: <b>${escapeHtml(s.register_number)}</b></span> · 
                      <span>${escapeHtml(s.class_label || '')} ${escapeHtml(s.program || '')}</span> · 
                      <span>${escapeHtml(s.institution_name || ('Institution ' + s.institution_code))}</span>
                    </div>
                  </div>
                </div>
              `);
              return true;
            } else {
              isVerified = false;
              const errMsg = data.error || 'Student not found in ERP records.';
              const isMismatch = !!data.institution_mismatch;
              const bg = isMismatch ? '#fffbeb' : '#fef2f2';
              const border = isMismatch ? '#fde68a' : '#fecaca';
              const color = isMismatch ? '#92400e' : '#991b1b';
              const icon = isMismatch ? '!' : '✗';
              const iconBg = isMismatch ? '#f59e0b' : '#ef4444';

              setStatus(`
                <div style="display:flex;align-items:center;gap:12px;background:${bg};border:1.5px solid ${border};border-radius:14px;padding:12px 16px;color:${color};font-size:13px;animation:fadeIn .25s ease">
                  <span style="width:26px;height:26px;border-radius:50%;background:${iconBg};color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:14px;flex:none">${icon}</span>
                  <div style="flex:1">${escapeHtml(errMsg)}</div>
                </div>
              `);
              return false;
            }
          } catch (e) {
            isVerified = false;
            setStatus(`
              <div style="display:flex;align-items:center;gap:10px;background:#fef2f2;border:1.5px solid #fecaca;border-radius:14px;padding:12px 16px;color:#991b1b;font-size:13px">
                <span style="font-weight:700">!</span> Could not connect to verification server. Please try again.
              </div>
            `);
            return false;
          } finally {
            verifyBtn.disabled = false;
            verifyBtn.textContent = 'Verify';
            if (indicator) indicator.style.display = 'none';
          }
        }

        verifyBtn.addEventListener('click', function(e) {
          e.preventDefault();
          verifyStudent(true);
        });

        regInput.addEventListener('keydown', function(e) {
          if (e.key === 'Enter') {
            e.preventDefault();
            verifyStudent(true);
          }
        });

        regInput.addEventListener('blur', function() {
          if (regInput.value.trim() && regInput.value.trim().toUpperCase() !== lastCheckedReg) {
            verifyStudent(false);
          }
        });

        regInput.addEventListener('input', function() {
          if (regInput.value.trim().toUpperCase() !== lastCheckedReg) {
            isVerified = false;
            const existingSuccess = statusBox.querySelector('.reg-card-verified');
            if (existingSuccess) {
              clearStatus();
            }
          }
        });

        if (submitForm) {
          submitForm.addEventListener('submit', async function(e) {
            syncEditorToTextarea();
            const reg = regInput.value.trim().toUpperCase();
            if (!reg) {
              e.preventDefault();
              regInput.focus();
              verifyStudent(true);
              return;
            }

            const cleanText = (editorEl ? (editorEl.innerText || editorEl.textContent || '') : '').replace(/[\u200B-\u200D\uFEFF\u00A0\s]+/g, ' ').trim();
            const hasImg = editorEl ? (editorEl.querySelector('img') !== null) : false;
            if (cleanText.length < 30 && !hasImg) {
              e.preventDefault();
              alert('Content is too short (at least 30 characters required).');
              if (editorEl) editorEl.focus();
              return;
            }

            if (!isVerified || reg !== lastCheckedReg) {
              e.preventDefault();
              const ok = await verifyStudent(true);
              if (ok) {
                syncEditorToTextarea();
                submitForm.submit();
              }
            }
          });
        }
      })();
      </script>
    </div>

  <!-- ══════════════════════════════════════════════════════════════════════════
       VIEW 2: DETAIL VIEW (review.php?id=...)
       ══════════════════════════════════════════════════════════════════════════ -->
  <?php elseif ($detail_sub):
    $d_status = (string) ($detail_sub['status'] ?? 'Pending Review');
    $status_badges = [
        'Pending Review'          => ['bg' => '#fefce8', 'text' => '#854d0e', 'label' => 'Waiting for coordinator'],
        'Returned by Admin'       => ['bg' => '#fef2f2', 'text' => '#991b1b', 'label' => 'Returned by Admin'],
        'Needs Revision'          => ['bg' => '#fef2f2', 'text' => '#b91c1c', 'label' => 'Returned to student'],
        'Pending Admin Approval' => ['bg' => '#eff6ff', 'text' => '#1e40af', 'label' => 'Waiting for admin'],
        'Published'               => ['bg' => '#f0fdf4', 'text' => '#15803d', 'label' => 'Published'],
        'Unpublished'             => ['bg' => '#f3f4f6', 'text' => '#4b5563', 'label' => 'Unpublished'],
    ];
    $s_badge = $status_badges[$d_status] ?? ['bg' => '#f0f0f5', 'text' => '#333', 'label' => $d_status];

    // Helper to find admin return note
    $admin_fb_detail = $detail_sub['admin_feedback'] ?? '';
    if (empty($admin_fb_detail) && !empty($detail_sub['feedback']) && $d_status === 'Returned by Admin') {
        $admin_fb_detail = $detail_sub['feedback'];
    }
    if (empty($admin_fb_detail) && !empty($detail_sub['history']) && is_array($detail_sub['history'])) {
        foreach (array_reverse($detail_sub['history']) as $h) {
            $act = strtolower($h['action'] ?? '');
            if (strpos($act, 'admin') !== false && (strpos($act, 'return') !== false || strpos($act, 'unpublish') !== false)) {
                $admin_fb_detail = $h['note'] ?? '';
                break;
            }
        }
    }
    if (empty($admin_fb_detail) && $d_status === 'Returned by Admin') {
        $admin_fb_detail = (string) ($detail_sub['feedback'] ?? '');
    }
  ?>

    <div style="margin-bottom:20px">
      <a href="review" style="font-weight:600;font-size:14px;color:var(--mute);text-decoration:none;display:inline-flex;align-items:center;gap:6px">← Back to all submissions</a>
    </div>

    <div class="detail-grid">
      <!-- Main Piece Details -->
      <div class="detail-card">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap">
          <span class="rev-badge" style="background:<?= e($s_badge['bg']) ?>;color:<?= e($s_badge['text']) ?>"><?= e($s_badge['label']) ?></span>
          <span class="rev-badge" style="background:#eff6ff;color:var(--accent);border-color:#d0e2ff"><?= e($detail_sub['category']) ?></span>
          <?php if (($detail_sub['submitted_by'] ?? 'student') !== 'student'): ?>
            <span class="rev-badge tag-coordinator">Submitted by coordinator (<?= e($detail_sub['submitted_by']) ?>)</span>
          <?php endif; ?>
        </div>

        <?php if ($d_status === 'Returned by Admin'): ?>
          <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:18px;padding:20px 24px;margin-bottom:24px">
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:10px">
              <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;background:#ef4444;color:#fff;font-weight:700;font-size:14px;flex:none">!</span>
              <div>
                <h3 style="font:700 1.2rem var(--display);color:#991b1b;margin:0;letter-spacing:-.02em">Returned by Editorial Admin</h3>
                <span style="font-size:13px;color:#7f1d1d">This piece was returned to you (coordinator) and <strong>has not been sent to the student yet</strong>.</span>
              </div>
            </div>
            <div style="background:#fff;border-left:3px solid #ef4444;border-radius:10px;padding:12px 16px;margin-top:12px">
              <small style="font:700 11px var(--sans);text-transform:uppercase;letter-spacing:.06em;color:#991b1b;display:block;margin-bottom:4px">Admin's Feedback / Revision Reason</small>
              <div style="font:italic 400 14px var(--serif);color:#1e293b;line-height:1.6"><?= nl2br(e($admin_fb_detail ?: 'Revision requested by editorial admin.')) ?></div>
            </div>
            <p style="font-size:13px;color:#7f1d1d;margin:12px 0 0">
              👉 Review the admin's notes above. Use the action form in the right sidebar to forward revision instructions to the student, or resubmit to admin.
            </p>
          </div>
        <?php endif; ?>

        <h1 style="font:700 clamp(2rem,4vw,2.8rem) var(--display);letter-spacing:-.035em;margin-bottom:16px"><?= e($detail_sub['title']) ?></h1>

        <!-- Student & ERP info (strictly omitting DOB and phone numbers) -->
        <div class="detail-meta">
          <div>
            <small>Student</small>
            <strong><?= e($detail_sub['name']) ?></strong>
          </div>
          <div>
            <small>Register Number</small>
            <strong><?= e($detail_sub['student_id']) ?></strong>
          </div>
          <div>
            <small>Class / Program</small>
            <?php
              $d_yr = trim((string)($detail_sub['year'] ?? ''));
              $d_pr = trim((string)($detail_sub['program'] ?? ''));
              $d_label = ($d_yr !== '' && $d_pr !== '' && strcasecmp($d_yr, $d_pr) !== 0)
                ? $d_yr . ' · ' . $d_pr
                : ($d_yr !== '' ? $d_yr : $d_pr);
            ?>
            <strong><?= e($d_label) ?></strong>
          </div>
          <div>
            <small>Submitted</small>
            <strong><?= date('M j, Y, g:i a', strtotime($detail_sub['time'])) ?></strong>
          </div>
        </div>

        <?php if ($student_consent_info !== null): ?>
          <div style="margin-bottom:20px">
            <?php if ($student_consent_info === 'received'): ?>
              <span class="consent-badge consent-ok">✓ Parental consent form received</span>
            <?php else: ?>
              <span class="consent-badge consent-missing">⚠ Under 18 · No consent form on file yet</span>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php 
        $d_img = !empty($detail_sub['image']) 
            ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($detail_sub['image']) : $detail_sub['image'])
            : (!empty($detail_sub['image_path']) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($detail_sub['image_path']) : $detail_sub['image_path']) : '');
        ?>
        <?php if (!empty($d_img)): ?>
          <img class="piece-image" src="<?= e($d_img) ?>" alt="Piece cover image">
        <?php endif; ?>

        <div class="piece-content">
          <?php 
          $raw_display_content = preg_replace('/\\\\+([\'"])/', '$1', (string)($detail_sub['content'] ?? ''));
          if (awis_is_html($raw_display_content)): ?>
            <?= awis_clean_html($raw_display_content) ?>
          <?php else: ?>
            <?= nl2br(e($raw_display_content)) ?>
          <?php endif; ?>
        </div>

        <?php if (!empty($detail_sub['feedback']) && $d_status !== 'Returned by Admin'): ?>
          <div style="background:#fefce8;border:1px solid #fef08a;border-radius:16px;padding:18px 20px;margin-top:24px">
            <small style="font:700 11px var(--sans);text-transform:uppercase;letter-spacing:.06em;color:#854d0e">Feedback sent to student</small>
            <p style="margin-top:6px;font:italic 400 14px var(--serif);color:var(--ink)"><?= nl2br(e($detail_sub['feedback'])) ?></p>
          </div>
        <?php endif; ?>
      </div>

      <!-- Sidebar: Actions & History -->
      <div>
        <?php
        $d_edit_req = function_exists('awis_get_edit_request') ? awis_get_edit_request($detail_sub['id']) : null;
        if ($d_edit_req && ($d_edit_req['state'] ?? '') === 'pending_coordinator'): ?>
          <div class="action-box" style="border-color:#fde68a;background:#fffbeb">
            <h3>Student Edit Request</h3>
            <p>The student has requested permission to edit this piece. Both coordinator and admin approval are required.</p>
            <p style="background:#fef3c7;border:1px solid #fcd34d;border-radius:10px;padding:10px 12px;font-size:13px;color:#92400e;margin-bottom:12px"><strong>Note:</strong> If approved for editing (by coordinator and admin), this writing will not be visible as Published until it is reviewed and published again.</p>
            <?php if (!empty($d_edit_req['reason'])): ?>
              <p style="background:#fff;border:1px solid #fde68a;border-radius:10px;padding:10px 12px;font-size:13px;color:var(--ink);margin-bottom:12px"><strong>Reason:</strong> <?= e($d_edit_req['reason']) ?></p>
            <?php endif; ?>
            <form method="post" action="review?id=<?= urlencode($detail_sub['id']) ?>" style="margin-bottom:10px">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="submission_id" value="<?= e($detail_sub['id']) ?>">
              <input type="hidden" name="action" value="approve_edit_request">
              <button class="btn btn-forward" type="submit" style="width:100%">Approve Edit (Send to Admin)</button>
            </form>
            <form method="post" action="review?id=<?= urlencode($detail_sub['id']) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="submission_id" value="<?= e($detail_sub['id']) ?>">
              <input type="hidden" name="action" value="decline_edit_request">
              <button class="btn btn-return" type="submit" style="width:100%">Decline Edit Request</button>
            </form>
          </div>
        <?php elseif ($d_edit_req && ($d_edit_req['state'] ?? '') === 'pending_admin'): ?>
          <div class="action-box" style="border-color:#bfdbfe;background:#eff6ff">
            <h3>Edit Request Status</h3>
            <p style="margin:0;color:#1e40af;font-weight:600">✓ Approved by you · Waiting for Admin approval.</p>
          </div>
        <?php elseif ($d_edit_req && ($d_edit_req['state'] ?? '') === 'approved'): ?>
          <div class="action-box" style="border-color:#bbf7d0;background:#f0fdf4">
            <h3>Edit Request Approved</h3>
            <p style="margin:0;color:#15803d;font-weight:600">✓ Approved by Coordinator &amp; Admin · Student can now edit.</p>
          </div>
        <?php endif; ?>

        <?php if ($d_status === 'Pending Review'): ?>
          <!-- Action 1: Return to student -->
          <div class="action-box">
            <h3>Return to student</h3>
            <p>Tell the student what to polish or add before we publish it. Minimum 10 characters.</p>
            <form method="post" action="review?id=<?= urlencode($detail_sub['id']) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="submission_id" value="<?= e($detail_sub['id']) ?>">
              <input type="hidden" name="action" value="return_to_student">
              <textarea name="feedback" rows="4" placeholder="Write constructive feedback for the student..." required minlength="10"></textarea>
              <button class="btn btn-return" type="submit" style="width:100%">Return for revision</button>
            </form>
          </div>

          <!-- Action 2: Forward to admin -->
          <div class="action-box">
            <h3>Forward to admin</h3>
            <p>Send this piece to the central editorial admin team for publication approval.</p>
            <form method="post" action="review?id=<?= urlencode($detail_sub['id']) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="submission_id" value="<?= e($detail_sub['id']) ?>">
              <input type="hidden" name="action" value="forward_to_admin">
              <textarea name="coord_note" rows="2" placeholder="Optional coordinator note for the admin..."></textarea>
              <button class="btn btn-forward" type="submit" style="width:100%">Forward to admin</button>
            </form>
          </div>
        <?php elseif ($d_status === 'Returned by Admin'): ?>
          <!-- Action 1: Send to student for revision -->
          <div class="action-box" style="border-color:#fecaca">
            <h3 style="color:#991b1b">Send to student for revision</h3>
            <p style="color:#7f1d1d;font-size:13px">Send this returned piece to the student with feedback so they can revise and resubmit in My Corner.</p>
            <form method="post" action="review?id=<?= urlencode($detail_sub['id']) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="submission_id" value="<?= e($detail_sub['id']) ?>">
              <input type="hidden" name="action" value="return_to_student">
              <label style="font:700 11px var(--sans);text-transform:uppercase;letter-spacing:.05em;color:var(--mute);display:block;margin-bottom:6px">Revision Instructions for Student</label>
              <textarea name="feedback" rows="5" placeholder="Add coordinator notes or instructions for the student..." required minlength="10"><?= e($admin_fb_detail) ?></textarea>
              <button class="btn btn-return" type="submit" style="width:100%;background:#dc2626;color:#fff;border-color:#b91c1c">Send to student for revision</button>
            </form>
          </div>

          <!-- Action 2: Resubmit to admin -->
          <div class="action-box">
            <h3>Resubmit to admin</h3>
            <p>If the revision was already addressed or clarified, you can resubmit directly to editorial admin.</p>
            <form method="post" action="review?id=<?= urlencode($detail_sub['id']) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="submission_id" value="<?= e($detail_sub['id']) ?>">
              <input type="hidden" name="action" value="forward_to_admin">
              <textarea name="coord_note" rows="2" placeholder="Optional note for admin explaining resubmission..."></textarea>
              <button class="btn btn-forward" type="submit" style="width:100%">Resubmit to admin</button>
            </form>
          </div>
        <?php else: ?>
          <div class="action-box" style="background:var(--alt);box-shadow:none">
            <h3>Current status: <?= e($s_badge['label']) ?></h3>
            <p>This piece is not waiting for your review. Actions are only available when a submission is in "Pending Review" or "Returned by Admin".</p>
          </div>
        <?php endif; ?>

        <!-- History Audit Log -->
        <div style="background:#fff;border:1px solid var(--line);border-radius:20px;padding:24px;box-shadow:0 6px 20px rgba(11,11,12,.03)">
          <h3 style="font:700 1.1rem var(--display);letter-spacing:-.025em;margin-bottom:12px">Submission history</h3>
          <div class="history-wrap">
            <?php
            $history = $detail_sub['history'] ?? [];
            if ($history):
              foreach (array_reverse($history) as $h): ?>
                <div class="history-item">
                  <b><?= e($h['action']) ?></b>
                  <?php if (!empty($h['note'])): ?><div style="font-size:13px;color:var(--ink);margin:4px 0">“<?= e($h['note']) ?>”</div><?php endif; ?>
                  <span>By <?= e($h['by']) ?> on <?= date('M j, Y, g:i a', strtotime($h['at'])) ?></span>
                </div>
              <?php endforeach;
            else: ?>
              <div style="color:var(--mute);font-size:13px">No recorded history events.</div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

  <!-- ══════════════════════════════════════════════════════════════════════════
       VIEW 3: LIST VIEW (review.php)
       ══════════════════════════════════════════════════════════════════════════ -->
  <?php else:
    // Status definitions & counts
    $tab_defs = [
        'Pending Review'          => ['label' => 'Waiting for coordinator'],
        'Returned by Admin'       => ['label' => 'Admin review'],
        'Needs Revision'          => ['label' => 'Returned to student'],
        'Pending Admin Approval' => ['label' => 'Waiting for admin'],
        'Published'               => ['label' => 'Published'],
        'Unpublished'             => ['label' => 'Unpublished'],
        'Edit Requests'           => ['label' => 'Edit requests'],
    ];

    $current_status = (string) ($_GET['status'] ?? 'Pending Review');
    if (!array_key_exists($current_status, $tab_defs)) {
        $current_status = 'Pending Review';
    }

    $search_query = trim((string) ($_GET['q'] ?? ''));

    // Compute counts for all tabs for this institution
    $tab_counts = [];
    foreach ($tab_defs as $st_key => $st_info) {
        if ($st_key === 'Edit Requests') {
            $all_inst = submissions_for_institution($inst_code, null);
            $er_cnt = 0;
            foreach ($all_inst as $item) {
                $er = function_exists('awis_get_edit_request') ? awis_get_edit_request((string) ($item['id'] ?? '')) : null;
                if ($er && ($er['state'] ?? '') === 'pending_coordinator') {
                    $er_cnt++;
                }
            }
            $tab_counts[$st_key] = $er_cnt;
        } else {
            $tab_counts[$st_key] = count(submissions_for_institution($inst_code, $st_key));
        }
    }

    // Retrieve submissions for the active tab and search
    if ($current_status === 'Edit Requests') {
        $all_matching = submissions_for_institution($inst_code, null, $search_query);
        $filtered = array_values(array_filter($all_matching, function ($item) {
            $er = function_exists('awis_get_edit_request') ? awis_get_edit_request((string) ($item['id'] ?? '')) : null;
            return ($er && ($er['state'] ?? '') === 'pending_coordinator');
        }));
    } else {
        $filtered = submissions_for_institution($inst_code, $current_status, $search_query);
    }

    // Pagination: 20 per page
    $per_page    = 20;
    $total_items = count($filtered);
    $total_pages = max(1, (int) ceil($total_items / $per_page));
    $current_page = max(1, min($total_pages, (int) ($_GET['p'] ?? 1)));
    $offset       = ($current_page - 1) * $per_page;
    $paged_items  = array_slice($filtered, $offset, $per_page);
  ?>

    <div class="pagehead" style="margin-bottom:28px">
      <span class="eyebrow">Coordinator Portal</span>
      <h1 style="font:700 clamp(2.2rem,5vw,3rem) var(--display);letter-spacing:-.035em;margin-top:6px">Review submissions</h1>
      <p class="lead">Submissions from students of <strong><?= e($inst_display) ?></strong>.</p>
    </div>

    <!-- Status Tabs -->
    <div class="rev-tabs" role="tablist">
      <?php foreach ($tab_defs as $st_key => $st_info):
        $is_act = ($st_key === $current_status);
        $tab_url = 'review?status=' . urlencode($st_key) . ($search_query !== '' ? '&q=' . urlencode($search_query) : '');
      ?>
        <a class="rev-tab <?= $is_act ? 'active' : '' ?>" href="<?= e($tab_url) ?>" role="tab" aria-selected="<?= $is_act ? 'true' : 'false' ?>">
          <?= e($st_info['label']) ?>
          <span class="count-badge"><?= (int) ($tab_counts[$st_key] ?? 0) ?></span>
        </a>
      <?php endforeach; ?>
    </div>

    <!-- Search Toolbar -->
    <div class="rev-toolbar">
      <form class="rev-search" method="get" action="review">
        <input type="hidden" name="status" value="<?= e($current_status) ?>">
        <input name="q" value="<?= e($search_query) ?>" placeholder="Search by title or student name..." aria-label="Search submissions">
        <button type="submit">Search</button>
        <?php if ($search_query !== ''): ?>
          <a href="review?status=<?= urlencode($current_status) ?>" class="btn line" style="padding:10px 16px;font-size:.9rem;border-radius:99px">Clear</a>
        <?php endif; ?>
      </form>
      <div style="font-size:.95rem;color:var(--mute)">
        Showing <?= count($paged_items) ?> of <?= $total_items ?> piece<?= $total_items === 1 ? '' : 's' ?>
      </div>
    </div>

    <!-- Submissions Table -->
    <?php if ($paged_items): ?>
      <div class="rev-table-wrap">
        <table class="rev-table">
          <thead>
            <tr>
              <th>Piece Title</th>
              <th>Student</th>
              <th>Class</th>
              <?php if ($current_status === 'Returned by Admin'): ?>
                <th>Admin Feedback</th>
              <?php endif; ?>
              <th>Date</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($paged_items as $row):
              $item_id   = (string) ($row['id'] ?? '');
              $review_url = 'review?id=' . urlencode($item_id);
              $is_waiting = ($current_status === 'Pending Review');
              $is_admin_ret = (($row['status'] ?? '') === 'Returned by Admin');
            ?>
              <tr>
                <td>
                  <a class="rev-title" href="<?= e($review_url) ?>"><?= e($row['title']) ?></a>
                  <div style="display:flex;align-items:center;gap:6px;margin-top:4px;flex-wrap:wrap">
                    <span class="rev-badge" style="background:#e0efff"><?= e($row['category']) ?></span>
                    <?php if ($is_admin_ret && $current_status !== 'Returned by Admin'): ?>
                      <span class="rev-badge" style="background:#fee2e2;color:#991b1b">Returned by Admin</span>
                    <?php endif; ?>
                    <?php if (($row['submitted_by'] ?? 'student') !== 'student'): ?>
                      <span class="rev-badge tag-coordinator">By coordinator</span>
                    <?php endif; ?>
                    <?php
                    $row_er = function_exists('awis_get_edit_request') ? awis_get_edit_request($item_id) : null;
                    if ($row_er && ($row_er['state'] ?? '') === 'pending_coordinator'): ?>
                      <span class="rev-badge" style="background:#fef3c7;color:#92400e">✎ Edit requested</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td>
                  <strong><?= e($row['name']) ?></strong>
                  <span style="color:var(--mute);font-size:.85rem;display:block"><?= e($row['student_id']) ?></span>
                </td>
                <td>
                  <?php
                    $r_yr = trim((string)($row['year'] ?? ''));
                    $r_pr = trim((string)($row['program'] ?? ''));
                  ?>
                  <?= e($r_yr !== '' ? $r_yr : $r_pr) ?>
                  <?php if ($r_pr !== '' && $r_yr !== '' && strcasecmp($r_pr, $r_yr) !== 0): ?>
                    <span style="color:var(--mute);font-size:.85rem;display:block"><?= e($r_pr) ?></span>
                  <?php endif; ?>
                </td>
                <?php if ($current_status === 'Returned by Admin'):
                  $admin_fb_row = $row['admin_feedback'] ?? '';
                  if (empty($admin_fb_row) && !empty($row['feedback'])) {
                      $admin_fb_row = $row['feedback'];
                  }
                  if (empty($admin_fb_row) && !empty($row['history']) && is_array($row['history'])) {
                      foreach (array_reverse($row['history']) as $h) {
                          $act = strtolower($h['action'] ?? '');
                          if (strpos($act, 'admin') !== false && (strpos($act, 'return') !== false || strpos($act, 'unpublish') !== false)) {
                              $admin_fb_row = $h['note'] ?? '';
                              break;
                          }
                      }
                  }
                ?>
                  <td style="max-width:320px">
                    <div style="background:#fef2f2;border:1.5px solid #fecaca;border-radius:10px;padding:8px 12px;font-size:.85rem;color:#991b1b">
                      <strong style="display:block;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:#b91c1c;margin-bottom:2px">Admin Note:</strong>
                      <span style="font-style:italic">“<?= e(mb_strimwidth($admin_fb_row ?: 'Returned by admin for revision', 0, 110, '...')) ?>”</span>
                    </div>
                  </td>
                <?php endif; ?>
                <td style="white-space:nowrap;color:var(--mute)">
                  <?= date('M j, Y', strtotime($row['time'])) ?>
                </td>
                <td>
                  <?php if ($current_status === 'Returned by Admin'): ?>
                    <a class="btn" href="<?= e($review_url) ?>" style="padding:8px 16px;font-size:.88rem;white-space:nowrap;background:#dc2626;color:#fff;border-color:#b91c1c">
                      Review &amp; Send →
                    </a>
                  <?php else: ?>
                    <a class="btn" href="<?= e($review_url) ?>" style="padding:8px 18px;font-size:.88rem;white-space:nowrap">
                      <?= $is_waiting ? 'Review piece' : 'Open' ?>
                    </a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <?php if ($total_pages > 1): ?>
        <div style="display:flex;justify-content:center;gap:8px;margin-top:32px">
          <?php for ($p = 1; $p <= $total_pages; $p++):
            $p_url = 'review?status=' . urlencode($current_status) . '&p=' . $p . ($search_query !== '' ? '&q=' . urlencode($search_query) : '');
          ?>
            <a class="btn <?= $p === $current_page ? '' : 'line' ?>" href="<?= e($p_url) ?>" style="padding:8px 16px;min-width:40px;text-align:center">
              <?= $p ?>
            </a>
          <?php endfor; ?>
        </div>
      <?php endif; ?>

    <?php else: ?>
      <div style="text-align:center;padding:70px 20px;border:1px dashed var(--line);border-radius:24px;background:var(--alt)">
        <h3 style="font:700 1.5rem var(--display);letter-spacing:-.025em;margin-bottom:8px">No submissions found</h3>
        <p style="color:var(--mute);max-width:36ch;margin:0 auto 20px;font-size:14px">
          <?= $search_query !== '' ? 'No submissions match your search.' : ($current_status === 'Returned by Admin' ? 'No pieces returned by admin currently waiting for coordinator action.' : 'There are currently no submissions under "' . e($tab_defs[$current_status]['label']) . '".') ?>
        </p>
        <?php if ($search_query !== ''): ?>
          <a class="btn line" href="review?status=<?= urlencode($current_status) ?>">Clear search filter</a>
        <?php endif; ?>
      </div>
    <?php endif; ?>

  <?php endif; ?>

</main>

<?php require __DIR__ . '/includes/footer.php'; ?>
