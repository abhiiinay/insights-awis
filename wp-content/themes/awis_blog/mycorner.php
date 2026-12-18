<?php
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/submissions.php';
require_once __DIR__ . '/includes/comments.php';

$_sr = rtrim($siteUrl, '/'); // e.g. http://localhost/markazawisblog
require_student_login($_sr . '/login');

$stu = current_student();

// Under-18 students can't submit until the ERP shows their consent form was received.
$needs_consent = student_needs_consent($stu);

// ── Categories ────────────────────────────────────────────────────────────────
$categories = ['Article', 'Essay', 'Poem', 'Story'];

if (!function_exists('awis_extract_poem_preview')) {
    function awis_extract_poem_preview(string $raw_content, int $max_lines = 6): array {
        $c_prep = preg_replace('/<br\s*\/?>/i', "\n", $raw_content);
        $c_prep = preg_replace('/<\/(p|div|li|blockquote)>/i', "\n", $c_prep);
        $c_clean = trim(strip_tags($c_prep));
        $raw_lines = preg_split('/\r\n|\r|\n/', $c_clean);
        $poem_lines = [];
        if (is_array($raw_lines)) {
            foreach ($raw_lines as $pl) {
                $trimmed = trim(html_entity_decode($pl, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($trimmed !== '') {
                    $poem_lines[] = $trimmed;
                }
            }
        }
        return [
            'lines'    => array_slice($poem_lines, 0, $max_lines),
            'has_more' => count($poem_lines) > $max_lines,
        ];
    }
}

// ── State variables (defaults; set by POST handler below) ─────────────────────
$submit_success   = false;
$submit_error     = [];
$is_revision_done = false;
$saved_edit_id    = '';
$is_draft_saved   = false;
$draft_deleted    = false;
$old              = [];

// ── Handle logout ─────────────────────────────────────────────────────────────
if (isset($_GET['logout'])) {
    student_logout();
    header('Location: ' . $_sr . '/login?bye=1');
    exit;
}

// ── Handle Draft Deletion ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_draft') {
    if (!csrf_ok()) {
        $submit_error[] = 'Session expired. Please refresh and try again.';
    } else {
        $del_id = field('draft_id', 40);
        $target = submission_find($del_id);
        if ($target && ($target['student_id'] ?? '') === $stu['id'] && ($target['status'] ?? '') === 'Draft') {
            if (submission_delete($del_id)) {
                portal_log('mycorner', $stu['id'], "delete_draft $del_id");
                $draft_deleted = true;
            } else {
                $submit_error[] = 'Could not delete draft. Please try again.';
            }
        } else {
            $submit_error[] = 'Draft not found or you do not have permission to delete it.';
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
    $safe_id = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $stu['id']);
    $fname   = 'inline_' . $safe_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    if (move_uploaded_file($file['tmp_name'], $updir . '/' . $fname)) {
        echo json_encode(['ok' => true, 'url' => 'images/uploads/' . $fname]);
        exit;
    } else {
        echo json_encode(['ok' => false, 'error' => 'Failed to save uploaded image.']);
        exit;
    }
}

// ── Revision edit check ───────────────────────────────────────────────────────
$editing_id       = '';
$editing_sub      = null;
$edit_req_success = '';
$edit_req_error   = '';
if (isset($_GET['edit'])) {
    $e_id = trim((string) $_GET['edit']);
    $found = submission_find($e_id);
    if ($found && ($found['student_id'] ?? '') === $stu['id']) {
        if (awis_can_student_edit($found)) {
            $editing_id  = $e_id;
            $editing_sub = $found;
        } else {
            $edit_req_error = 'Editing this work requires approval from both your coordinator and admin. Please click "Request Edit" first.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['editing_id'])) {
    $e_id = trim((string) $_POST['editing_id']);
    $found = submission_find($e_id);
    if ($found && ($found['student_id'] ?? '') === $stu['id']) {
        if (awis_can_student_edit($found)) {
            $editing_id  = $e_id;
            $editing_sub = $found;
        } else {
            $edit_req_error = 'Editing this work requires approval from both your coordinator and admin.';
        }
    }
}

$existing_image = '';
if ($editing_sub) {
    $existing_image = (string) ($editing_sub['image'] ?? ($editing_sub['image_path'] ?? ''));
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $old = [
            'title'    => (string) ($editing_sub['title'] ?? ''),
            'category' => (string) ($editing_sub['category'] ?? ''),
            'content'  => (string) ($editing_sub['content'] ?? ''),
            'image'    => $existing_image,
        ];
    } else {
        $old['image'] = !empty($_POST['existing_image']) ? field('existing_image', 255) : $existing_image;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'request_edit') {
    $req_sub_id = field('submission_id', 40);
    if (!csrf_ok()) {
        $edit_req_error = 'Session expired. Please refresh and try again.';
    } else {
        $target = submission_find($req_sub_id);
        if (!$target || ($target['student_id'] ?? '') !== $stu['id']) {
            $edit_req_error = 'Submission not found.';
        } elseif (awis_can_student_edit($target)) {
            $edit_req_success = 'This submission is already unlocked for editing.';
        } else {
            $cur_req = awis_get_edit_request($req_sub_id);
            if ($cur_req && in_array($cur_req['state'] ?? '', ['pending_coordinator', 'pending_admin'], true)) {
                $edit_req_error = 'An edit request for this work is already pending approval.';
            } else {
                $reason = field('edit_reason', 500);
                awis_set_edit_request($req_sub_id, [
                    'state'        => 'pending_coordinator',
                    'requested_at' => current_time('mysql'),
                    'student_id'   => $stu['id'],
                    'reason'       => $reason,
                ]);
                submission_update($req_sub_id, function (array &$s) use ($stu, $reason) {
                    $s['history'][] = [
                        'at'     => current_time('mysql'),
                        'by'     => $stu['id'],
                        'action' => 'Edit requested by student',
                        'note'   => $reason !== '' ? $reason : 'Student requested permission to edit this work',
                    ];
                });
                portal_log('mycorner', $stu['id'], 'request_edit ' . $req_sub_id);
                $edit_req_success = 'Edit request sent! Both your coordinator and admin must approve before you can edit this work.';
            }
        }
    }
    $active_tab = 'submissions';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_work') {
    $post_edit_id  = field('editing_id', 40);
    $submit_action = isset($_POST['submit_action']) && $_POST['submit_action'] === 'save_draft' ? 'save_draft' : 'submit_for_review';
    $is_draft      = ($submit_action === 'save_draft');

    if (!csrf_ok()) {
        $submit_error[] = 'Session expired. Please refresh and try again.';
    } elseif (!$is_draft && $needs_consent) {
        $submit_error[] = 'You can submit once your institution has received your parental consent form.';
    } else {
        $raw_cat = field('category', 60);
        if (strcasecmp($raw_cat, 'Poetry') === 0) $raw_cat = 'Poem';
        if (strcasecmp($raw_cat, 'Short Story') === 0 || strcasecmp($raw_cat, 'Stories') === 0) $raw_cat = 'Story';
        if (strcasecmp($raw_cat, 'Articles') === 0) $raw_cat = 'Article';
        if (strcasecmp($raw_cat, 'Essays') === 0) $raw_cat = 'Essay';

        $old = [
            'title'    => field('title', 160),
            'category' => $raw_cat,
            'content'  => awis_clean_html(field('content', 500000)),
        ];

        if (field('website2') !== '') {
            $submit_success = true; // honeypot
        }

        $raw_text       = html_entity_decode(strip_tags($old['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain_text     = trim(preg_replace('/[\s\x{00a0}\x{200b}]+/u', ' ', $raw_text));
        $has_inline_img = (strpos($old['content'], '<img') !== false);

        if ($is_draft) {
            // Require content before saving as a draft
            if ($plain_text === '' && !$has_inline_img) {
                $submit_error[] = 'Please add some content before saving as a draft.';
            }
            // Draft title default if empty
            if (trim($old['title']) === '') {
                $old['title'] = 'Untitled Draft';
            }
        } else {
            // Full validation for coordinator review
            if (mb_strlen($old['title']) < 2) $submit_error[] = 'Please enter a title (at least 2 characters).';
            if (!in_array($old['category'], $categories, true)) $submit_error[] = 'Please choose a category.';
            if (mb_strlen($plain_text) < 30 && !$has_inline_img) {
                $submit_error[] = 'Content is too short. Please write more (at least 30 characters).';
            }
        }

        // Cover image upload with getimagesize check (mandatory for submission for review)
        $image_path = '';
        if (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
            $info    = @getimagesize($_FILES['image']['tmp_name']);
            $mime    = $info['mime'] ?? '';
            if (!isset($allowed[$mime])) {
                $submit_error[] = 'Only JPG, PNG, GIF or WebP images are accepted.';
            } elseif ($_FILES['image']['size'] > 2 * 1024 * 1024) {
                $submit_error[] = 'Cover image is not suitable: file size exceeds 2 MB (uploaded file was ' . round($_FILES['image']['size'] / (1024 * 1024), 2) . ' MB).';
            } else {
                $updir = __DIR__ . '/images/uploads';
                if (!is_dir($updir)) mkdir($updir, 0755, true);
                $safe_id = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $stu['id']);
                $fname   = 'sub_' . $safe_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
                if (move_uploaded_file($_FILES['image']['tmp_name'], $updir . '/' . $fname)) {
                    $image_path = 'images/uploads/' . $fname;
                } else {
                    $submit_error[] = 'Could not save the image. Please try again.';
                }
            }
        } elseif (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_INI_SIZE) {
            $submit_error[] = 'Cover image is not suitable: exceeds the maximum allowed upload limit (max 2 MB).';
        } elseif (!$is_draft) {
            // When submitting for review, a cover image is strictly required
            $has_existing = false;
            if ($post_edit_id !== '') {
                $target_check = submission_find($post_edit_id);
                if ($target_check && !empty($target_check['image']) && empty($_POST['remove_current_image'])) {
                    $has_existing = true;
                }
            }
            if (!$has_existing) {
                $submit_error[] = 'Cover image is mandatory. Please upload a cover image for your writing.';
            }
        }

        if (!$submit_error) {
            // Check if this is updating an existing submission or draft
            if ($post_edit_id !== '') {
                $target = submission_find($post_edit_id);
                if (!$target || ($target['student_id'] ?? '') !== $stu['id'] || !awis_can_student_edit($target)) {
                    $submit_error[] = 'Editing this piece requires approval from both your coordinator and admin.';
                } else {
                    $is_revision  = (($target['status'] ?? '') === 'Needs Revision');
                    $was_draft    = (($target['status'] ?? '') === 'Draft');
                    $remove_image = !empty($_POST['remove_current_image']);
                    $updated = submission_update($post_edit_id, function (array &$s) use ($old, $image_path, $remove_image, $stu, $is_revision, $is_draft, $was_draft) {
                        $s['title']    = $old['title'];
                        $s['category'] = $old['category'];
                        $s['content']  = $old['content'];
                        if ($remove_image) {
                            $s['image'] = '';
                        } elseif ($image_path !== '') {
                            $s['image'] = $image_path;
                        }

                        if ($is_draft) {
                            $s['status'] = 'Draft';
                            $s['history'][] = [
                                'at'     => current_time('mysql'),
                                'by'     => $stu['id'],
                                'action' => 'Draft saved by student',
                                'note'   => 'Student saved draft to edit later',
                            ];
                        } else {
                            $s['status'] = 'Pending Review';
                            $s['history'][] = [
                                'at'     => current_time('mysql'),
                                'by'     => $stu['id'],
                                'action' => $is_revision ? 'Resubmitted by student' : ($was_draft ? 'Submitted by student' : 'Updated by student'),
                                'note'   => $is_revision ? 'Student revised work based on feedback' : ($was_draft ? 'Draft completed and submitted for review' : 'Student updated submission details'),
                            ];
                        }
                    });

                    if ($updated) {
                        awis_set_edit_request($post_edit_id, null);
                        portal_log('mycorner', $stu['id'], ($is_draft ? "draft_save " : ($is_revision ? "resubmit " : "update ")) . $post_edit_id);
                        $submit_success = true;
                        $is_draft_saved = $is_draft;
                        $is_revision_done = (!$is_draft && $is_revision);
                        $saved_edit_id = $post_edit_id;
                        $old = [];
                        $editing_id = '';
                        $editing_sub = null;
                    } else {
                        $submit_error[] = 'Could not update your work. Please try again.';
                    }
                }
            } else {
                // New submission or new draft
                $record = [
                    'id'               => bin2hex(random_bytes(8)),
                    'student_id'       => $stu['id'],
                    'name'             => $stu['name'],
                    'institution'      => !empty($stu['institution']) ? $stu['institution'] : 'Test Higher Secondary School',
                    'institution_code' => !empty($stu['institution_code']) ? $stu['institution_code'] : 'INST-A',
                    'program'          => $stu['program'],
                    'year'             => $stu['year'],
                    'title'            => $old['title'],
                    'category'         => $old['category'],
                    'content'          => $old['content'],
                    'image'            => $image_path,
                    'status'           => $is_draft ? 'Draft' : 'Pending Review',
                    'feedback'         => '',
                    'submitted_by'     => 'student',
                    'history'          => [
                        [
                            'at'     => current_time('mysql'),
                            'by'     => $stu['id'],
                            'action' => $is_draft ? 'Draft saved by student' : 'Submitted by student',
                            'note'   => $is_draft ? 'Initial draft saved to edit later' : 'Initial submission',
                        ]
                    ],
                    'time'             => current_time('mysql'),
                ];

                $new_id = submission_create($record);
                if ($new_id) {
                    portal_log('mycorner', $stu['id'], ($is_draft ? "draft_new " : "submit ") . $new_id);
                    $submit_success = true;
                    $is_draft_saved = $is_draft;
                    $saved_edit_id  = $new_id;
                    $old = [];
                } else {
                    $submit_error[] = 'Could not save your work. Please contact the coordinator.';
                }
            }
        }
    }
}

// ── Load this student's submissions and drafts ────────────────────────────────
$all_subs = submissions_all();
$my_submissions = [];
$my_drafts = [];
foreach ($all_subs as $s) {
    if (($s['student_id'] ?? '') === $stu['id']) {
        if (($s['status'] ?? '') === 'Draft') {
            $my_drafts[] = $s;
        } else {
            $my_submissions[] = $s;
        }
    }
}
usort($my_submissions, function ($a, $b) {
    return strcmp((string) ($b['time'] ?? ''), (string) ($a['time'] ?? ''));
});
usort($my_drafts, function ($a, $b) {
    return strcmp((string) ($b['time'] ?? ''), (string) ($a['time'] ?? ''));
});

// ── Active tab ────────────────────────────────────────────────────────────────
$valid_tabs = ['submit', 'drafts', 'submissions', 'comments'];
$active_tab = (isset($_GET['tab']) && in_array($_GET['tab'], $valid_tabs, true)) ? $_GET['tab'] : 'submit';
if ($submit_success) {
    $active_tab = $is_draft_saved ? 'drafts' : 'submissions';
}
if ($draft_deleted) {
    $active_tab = 'drafts';
}
if ($editing_id !== '') $active_tab = 'submit';
if (isset($_GET['view']) && !isset($_GET['tab'])) $active_tab = 'submissions';
$view_id = isset($_GET['view']) ? trim((string) $_GET['view']) : '';

// ── My comments (on published work) ───────────────────────────────────────────
$my_comments = awis_comments_for_student($stu['name']);
$comments_count = count($my_comments);

$pageTitle = 'My Corner';
$active    = 'mycorner';
require __DIR__ . '/includes/header.php';

// Status config
$status_cfg = [
    'Draft'                  => ['bg' => '#f0f0f5', 'color' => '#62626f', 'icon' => '✦'],
    'Pending Review'         => ['bg' => '#fff4cc', 'color' => '#9a6b00', 'icon' => '⏳'],
    'Returned by Admin'      => ['bg' => '#fff4cc', 'color' => '#9a6b00', 'icon' => '⏳'],
    'Needs Revision'         => ['bg' => '#ffe1e6', 'color' => '#c0392b', 'icon' => '✎'],
    'Pending Admin Approval' => ['bg' => '#e0efff', 'color' => '#1a4a8a', 'icon' => '⏳'],
    'Published'              => ['bg' => '#d9f7e8', 'color' => '#0a7040', 'icon' => '✓'],
    'Unpublished'            => ['bg' => '#f3f4f6', 'color' => '#4b5563', 'icon' => '⊘'],
];
?>
<style>
/* ═══ My Corner page ═══════════════════════════════════════════════════════ */
.mc-header{padding:40px 0 0;display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:20px}
.mc-header h1{font:700 clamp(32px,5.2vw,56px)/1.04 var(--display);letter-spacing:-.04em;color:var(--ink)}
.mc-header .student-chip{display:flex;align-items:center;gap:12px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:6px 18px 6px 6px;box-shadow:0 4px 16px rgba(11,11,12,.04)}
.mc-avatar-big{width:44px;height:44px;border-radius:50%;background:var(--accent);display:grid;place-items:center;font:700 16px var(--display);color:#fff;flex:none}
.mc-student-info b{display:block;font:600 15px var(--display);letter-spacing:-.02em;color:var(--ink)}
.mc-student-info span{color:var(--mute);font-size:13px}
.mc-logout{display:inline-flex;align-items:center;gap:6px;font:600 13px var(--sans);color:var(--mute);text-decoration:none;border:1px solid #d4d4d8;border-radius:999px;padding:5px 14px;transition:all .2s;margin-top:6px}
.mc-logout:hover{border-color:var(--ink);color:var(--ink)}

/* ERP info banner */
.erp-banner{display:flex;gap:0;border:1px solid var(--line);border-radius:20px;overflow:hidden;margin:32px 0 0;background:var(--alt);flex-wrap:wrap}
.erp-field{flex:1 1 180px;padding:18px 22px;border-right:1px solid var(--line)}
.erp-field:last-child{border-right:none}
.erp-field label{display:block;font:600 11px var(--sans);letter-spacing:.08em;text-transform:uppercase;color:var(--mute);margin-bottom:4px}
.erp-field strong{display:block;font:700 15px var(--display);letter-spacing:-.02em;color:var(--ink);word-break:break-word;overflow-wrap:break-word}
.erp-note{display:flex;align-items:center;gap:8px;background:var(--accent-tint);border:1px solid var(--accent-soft);border-radius:12px;padding:10px 16px;margin-top:14px;font-size:13px;color:var(--accent)}
.erp-note svg{flex:none}

/* Revision & Edit banner */
.revision-banner{background:var(--alt);border:1px solid #fed7d7;border-radius:20px;padding:22px 26px;margin-bottom:28px}
.revision-banner h3{font:700 18px var(--display);letter-spacing:-.02em;margin-bottom:6px;color:var(--ink)}
.revision-banner p{color:var(--text);margin:6px 0 0;font-size:15px}
.revision-banner-edit{background:#f0f7ff;border-color:#bfdbfe}
.revision-banner-draft{background:var(--alt);border-color:var(--line)}
.banner-pill{display:inline-flex;align-items:center;padding:4px 12px;border-radius:999px;font:600 12px var(--sans);letter-spacing:.04em;text-transform:uppercase;border:1px solid transparent;margin-bottom:6px}
.banner-revision{background:#fee2e2;color:#b91c1c}
.banner-edit-pill{background:#dbeafe;color:#1e40af}
.banner-draft-pill{background:#e4e4e7;color:#3f3f46}
.banner-feedback-quote{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 18px;margin:12px 0 8px;font:italic 400 15px/1.6 var(--sans);color:var(--text)}

/* Submit & Draft action row */
.submit-action-bar{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:28px}
.btn-save-draft{background:#fff;color:var(--ink);border:1px solid #d4d4d8;border-radius:999px;padding:13px 26px;font:600 15px var(--sans);cursor:pointer;transition:all .2s;display:inline-flex;align-items:center;gap:8px}
.btn-save-draft:hover{background:#fafafa;border-color:var(--ink);transform:translateY(-1px)}
.btn-save-draft.btn-draft-disabled{opacity:0.55;cursor:not-allowed}
.btn-save-draft.btn-draft-disabled:hover{transform:none;background:#fff;border-color:#d4d4d8}
.draft-card{border-left:4px solid var(--soft)}

/* Field validation */
.field-feedback{margin-top:7px;display:none;align-items:center;gap:7px;font:600 13px var(--sans);color:#c53030;animation:fadeInDown .2s ease}
.field-feedback.is-visible{display:flex}
.field-feedback svg{flex:none}
.field-hint{display:block;margin-top:6px;font-size:13px;color:var(--mute)}
.field input.is-invalid,
.field select.is-invalid,
.field textarea.is-invalid{border-color:#e53e3e!important;background:#fff5f5!important;box-shadow:0 0 0 3px rgba(229,62,62,.15)!important}
.field input.is-valid,
.field select.is-valid,
.field textarea.is-valid{border-color:#38a169!important}
.content-meta-bar{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-top:8px;flex-wrap:wrap}
.content-counter{font:600 12px var(--sans);color:var(--mute);background:#f4f4f5;border:1px solid #e4e4e7;padding:4px 12px;border-radius:999px;transition:all .2s}
.content-counter.is-valid{color:#22543d;background:#f0fff4;border-color:#c6f6d5}
.content-counter.is-invalid{color:#c53030;background:#fff5f5;border-color:#fed7d7}

/* Unsaved Changes Warning Box / Modal */
.unsaved-modal-backdrop{position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(11,11,12,.6);-webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px);z-index:999999;display:none;place-items:center;padding:20px;opacity:0;transition:opacity .2s ease}
.unsaved-modal-backdrop.is-open{display:grid;opacity:1}
.unsaved-modal-card{background:#fff;border:1px solid var(--line);border-radius:24px;box-shadow:0 24px 64px rgba(11,11,12,.18);max-width:540px;width:100%;padding:32px 36px;animation:slideUp .25s cubic-bezier(.16,1,.3,1)}
.unsaved-header{display:flex;align-items:center;gap:16px;margin-bottom:18px}
.unsaved-icon{width:48px;height:48px;border-radius:50%;background:#fff5f5;border:1px solid #fed7d7;display:grid;place-items:center;color:#e53e3e;font-size:1.4rem;flex:none}
.unsaved-header h3{font:700 20px var(--display);letter-spacing:-.025em;margin:0 0 2px;color:var(--ink)}
.unsaved-body{color:var(--text);font-size:15px;line-height:1.6;margin-bottom:26px}
.unsaved-alert-callout{background:#fff5f5;border:1px solid #fed7d7;border-radius:14px;padding:14px 18px;margin-bottom:14px;color:#c53030;font-weight:600;font-size:14px;display:flex;align-items:center;gap:10px}
.unsaved-actions{display:flex;justify-content:flex-end;align-items:center;gap:10px;flex-wrap:wrap}
.btn-unsaved-stay{background:#fff;color:var(--ink);border:1px solid #d4d4d8;padding:10px 18px;border-radius:999px;font:600 14px var(--sans);cursor:pointer;transition:all .2s}
.btn-unsaved-stay:hover{border-color:var(--ink);background:#fafafa}
.btn-unsaved-leave{background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;padding:10px 20px;border-radius:999px;font:600 14px var(--sans);cursor:pointer;transition:all .2s;text-decoration:none}
.btn-unsaved-leave:hover{background:#b91c1c;color:#fff}
.btn-unsaved-save{background:var(--ink);color:#fff;border:1px solid var(--ink);padding:10px 22px;border-radius:999px;font:600 14px var(--sans);cursor:pointer;transition:all .2s;display:inline-flex;align-items:center;gap:8px}
.btn-unsaved-save:hover{background:var(--accent);border-color:var(--accent);transform:translateY(-1px);box-shadow:0 6px 16px rgba(26,83,135,.2)}
.image-limit-modal-backdrop{z-index:1000005!important}
.image-limit-icon-badge{background:#fff7ed!important;border-color:#ffedd5!important;color:#f59e0b!important}

/* Consent notice for under-18 students */
.consent-note{border:1px solid #fef08a;border-radius:20px;background:#fefce8;padding:24px 28px;margin-bottom:32px}
.consent-note h2{font:700 20px var(--display);letter-spacing:-.025em;margin-bottom:8px;color:var(--ink)}
.consent-note p{color:var(--text);max-width:60ch;font-size:15px}
.btn[disabled]{opacity:.45;cursor:not-allowed}

/* Tabs */
.mc-tabs{display:flex;gap:8px;border:none;border-radius:0;margin:36px 0 0;background:transparent;width:auto;flex-wrap:wrap}
.mc-tab{padding:10px 22px;font:600 14px var(--sans);border-radius:999px;border:1px solid #d4d4d8;background:#fff;color:var(--text);transition:all .2s;display:flex;align-items:center;gap:8px;text-decoration:none}
.mc-tab.active{background:var(--ink);border-color:var(--ink);color:#fff}
.mc-tab:hover:not(.active){border-color:var(--ink);color:var(--ink)}
.tab-count{display:inline-grid;place-items:center;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:#f4f4f5;font:600 11px var(--sans);color:var(--text)}
.mc-tab.active .tab-count{background:rgba(255,255,255,.2);color:#fff}

/* Tab panels */
.mc-panel{margin:36px 0 80px;display:none}
.mc-panel.active{display:block}

/* Submit form */
.mc-form{display:grid;grid-template-columns:1.5fr 1fr;gap:48px;align-items:start}
.mc-tips{border:1px solid var(--line);border-radius:24px;padding:28px;background:var(--alt);position:sticky;top:100px}
.mc-tips h3{font:700 18px var(--display);letter-spacing:-.025em;margin-bottom:14px;color:var(--ink)}
.mc-tips ul{padding-left:18px;display:grid;gap:8px;color:var(--mute);font-size:14px}
.mc-tips p{margin-top:14px;color:var(--mute);font-size:13px}

/* Submit success */
.sub-success{display:flex;flex-direction:column;align-items:flex-start;gap:14px;background:#f0fff4;border:1px solid #c6f6d5;border-radius:20px;padding:32px;margin-bottom:36px}
.sub-success h2{font:700 24px var(--display);letter-spacing:-.03em;color:#22543d}
.sub-success p{color:#2f855a;font-size:15px}

/* Submissions list */
.sub-list{display:grid;gap:18px;margin-top:0}
.sub-card{border:1px solid var(--line);border-radius:20px;overflow:hidden;background:#fff;transition:transform .2s,box-shadow .2s,border-color .2s}
.sub-card:hover{transform:translateY(-2px);box-shadow:0 12px 28px rgba(11,11,12,.06);border-color:#d4d4d8}
.sub-card-top{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;padding:24px 28px 14px}
.sub-card h3{font:700 1.35rem var(--display);letter-spacing:-.04em}
.sub-card .meta-row{display:flex;gap:10px;flex-wrap:wrap;margin-top:6px}
.sub-badge{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;border:1px solid var(--line);font:600 12px var(--sans);background:var(--alt);color:var(--ink)}
.sub-cat-badge{background:#f0f7ff;border-color:#d0e2ff;color:#1a5387}
.sub-meta-badge{background:var(--alt);border-color:var(--line);color:var(--mute)}
.sub-date{color:var(--mute);font-size:13px;align-self:flex-start;white-space:nowrap;margin-top:4px}
.sub-status{display:inline-flex;align-items:center;gap:6px;padding:4px 12px;border-radius:999px;border:1px solid currentColor;font:600 12px var(--sans);white-space:nowrap}

/* Sub Card Body Layout (Cover Image + Content Snippet side-by-side) */
.sub-card-body-row{display:flex;gap:24px;align-items:stretch;margin:0 28px 18px}
.sub-card-body-row.has-img .sub-img-wrap{flex:0 0 380px;max-width:380px;width:380px;margin:0;border-radius:14px;overflow:hidden;border:1px solid var(--line);background:var(--alt,#f8f9fa);box-shadow:0 2px 8px rgba(11,11,12,.04);height:auto;max-height:240px;align-self:flex-start}
.sub-card-body-row.has-img .sub-img{display:block;width:100%;height:100%;max-height:240px;aspect-ratio:16/10;object-fit:cover;object-position:center;border:none;margin:0;border-radius:0;box-shadow:none;transition:transform .25s ease}
.sub-card:hover .sub-img{transform:scale(1.02)}
.sub-card-snippet{color:#333;font:400 1rem/1.65 var(--serif);background:var(--alt);border-left:3.5px solid var(--accent);padding:14px 20px;border-radius:0 14px 14px 0}
.sub-card-body-row.has-img .sub-card-snippet{flex:1;min-width:0;margin:0;display:flex;flex-direction:column;justify-content:center}
.sub-card-body-row.no-img .sub-card-snippet{margin:0;width:100%}
.sub-card-snippet p{margin:0;display:-webkit-box;-webkit-line-clamp:6;line-clamp:6;-webkit-box-orient:vertical;overflow:hidden}
.sub-card-snippet--poem{font:italic 400 .98rem/1.55 var(--serif);color:#2c2c2e}
.sub-poem-lines{display:flex;flex-direction:column;gap:3px}
.sub-poem-line{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;line-height:1.55}
.sub-poem-more{display:block;color:var(--mute);font-style:normal;font-size:15px;line-height:1;margin-top:2px;letter-spacing:2px}

.sub-feedback{border-top:1px solid var(--line);padding:18px 28px;background:var(--alt)}
.sub-feedback label{display:flex;align-items:center;gap:6px;font:700 11px var(--sans);letter-spacing:.06em;text-transform:uppercase;color:var(--mute);margin-bottom:6px}
.sub-feedback p{color:var(--ink);font:italic 400 1.02rem/1.5 var(--serif);margin:0}
.sub-feedback.empty p{color:var(--mute);font-style:normal;font-size:14px}
.sub-feedback.sub-feedback-active{background:#fefce8}
.sub-feedback.sub-feedback-active label{color:#854d0e;font-weight:700}
.sub-feedback.sub-feedback-active p{color:#111;font-weight:500}
.fb-dot{width:8px;height:8px;border-radius:50%;background:#dc2626;display:inline-block;animation:pulseDot 1.5s infinite}
@keyframes pulseDot{0%{transform:scale(.9);opacity:.8}50%{transform:scale(1.3);opacity:1}100%{transform:scale(.9);opacity:.8}}

@media (max-width:768px){
  .sub-card-body-row{flex-direction:column;gap:14px;margin:0 20px 16px}
  .sub-card-body-row.has-img .sub-img-wrap{width:100%;max-width:100%;flex:none}
  .sub-card-body-row.has-img .sub-card-snippet{width:100%}
}

/* Sub Card Actions Bar */
.sub-card-actions{padding:14px 28px;border-top:1px solid var(--line);background:#fff;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.sub-actions-left, .sub-actions-right{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.btn-view-sub{background:var(--ink);color:#fff;border:1px solid var(--ink);padding:8px 18px;font-size:13px;font-weight:600;display:inline-flex;align-items:center;gap:8px;border-radius:999px;cursor:pointer;transition:all .2s;text-decoration:none}
.btn-view-sub:hover{background:var(--accent);border-color:var(--accent);color:#fff;transform:translateY(-1px)}
.btn-edit-sub{padding:8px 18px;font-size:13px;font-weight:600;display:inline-flex;align-items:center;gap:7px;border-radius:999px;text-decoration:none;transition:all .2s;border:1px solid var(--line);background:#fff;color:var(--ink)}
.btn-edit-sub:hover{border-color:var(--ink)}
.btn-edit-sub.btn-urgent{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.btn-edit-sub.btn-urgent:hover{background:#b91c1c;color:#fff}
.btn-live-sub{background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;padding:8px 18px;font-size:13px;font-weight:600;display:inline-flex;align-items:center;gap:6px;border-radius:999px;text-decoration:none;transition:all .2s}
.btn-live-sub:hover{background:#15803d;color:#fff}

/* Sub success banner in Tab 2 */
.sub-success-banner{display:flex;align-items:flex-start;gap:16px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:20px;padding:20px 24px;margin-bottom:28px}
.ssb-icon{width:40px;height:40px;border-radius:50%;background:#dcfce7;border:1px solid #86efac;display:grid;place-items:center;flex:none;color:#15803d}
.ssb-text h3{font:700 1.25rem var(--display);letter-spacing:-.03em;margin:0 0 4px}
.ssb-text p{color:var(--ink);margin:0;font-size:14px}

/* ── MODAL STYLES ────────────────────────────────────────────────────────── */
.sub-modal-backdrop{position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(11,11,12,.6);-webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px);z-index:99999;display:none;place-items:center;padding:20px;opacity:0;transition:opacity .25s ease}
.sub-modal-backdrop.is-open{display:grid;opacity:1}
body.sub-modal-open{overflow:hidden}
.sub-modal-card{background:#fff;border:1px solid var(--line);border-radius:24px;box-shadow:0 25px 60px rgba(11,11,12,.2);max-width:840px;width:100%;max-height:90vh;display:flex;flex-direction:column;overflow:hidden;transform:scale(.96) translateY(12px);transition:transform .25s cubic-bezier(.16,1,.3,1)}
.sub-modal-backdrop.is-open .sub-modal-card{transform:scale(1) translateY(0)}
.sub-modal-header{padding:20px 28px;border-bottom:1px solid var(--line);display:flex;justify-content:space-between;align-items:flex-start;gap:16px;background:#fff}
.sub-modal-badges{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px}
.sub-modal-title{font:700 clamp(1.4rem,3vw,1.9rem)/1.15 var(--display);letter-spacing:-.035em;margin:0 0 6px}
.sub-modal-date{font-size:13px;color:var(--mute);display:flex;align-items:center;gap:6px}
.sub-modal-close{width:36px;height:36px;border-radius:50%;border:1px solid var(--line);background:var(--alt);display:grid;place-items:center;cursor:pointer;color:var(--ink);transition:all .2s;flex:none}
.sub-modal-close:hover{background:var(--ink);color:#fff}
.sub-modal-body{padding:28px;overflow-y:auto;flex:1}
.sub-modal-author-strip{display:flex;align-items:center;gap:14px;padding:12px 18px;background:var(--alt);border:1px solid var(--line);border-radius:14px;margin-bottom:24px}
.sm-avatar{width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg,var(--accent),#2b7cb3);border:1px solid rgba(0,0,0,.06);display:grid;place-items:center;color:#fff;font:700 13px var(--display);flex:none}
.sm-author-meta b{display:block;font:700 14px var(--display);letter-spacing:-.02em}
.sm-author-meta span{color:var(--mute);font-size:13px}
.sub-modal-img-box{margin-bottom:24px;border:1px solid var(--line);border-radius:16px;overflow:hidden;max-height:360px;background:#000}
.sub-modal-img-box img{width:100%;height:100%;object-fit:cover;display:block}
.sub-modal-feedback-box{background:#fefce8;border:1px solid #fef08a;border-radius:16px;padding:18px 22px;margin-bottom:24px}
.sm-feedback-head{display:flex;align-items:center;gap:8px;margin-bottom:6px;color:#854d0e}
.sm-feedback-head strong{font:700 12px var(--sans);letter-spacing:.04em;text-transform:uppercase}
.sm-feedback-content{font:italic 400 1.05rem/1.6 var(--serif);color:var(--ink);margin:0}
.sub-modal-status-note{background:#eff6ff;border:1px solid #bfdbfe;border-radius:14px;padding:14px 18px;margin-bottom:24px;font-size:14px;color:#1e40af;display:flex;align-items:center;gap:10px}
.sub-modal-content-wrap{margin-bottom:28px}
.content-header-strip{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}
.ch-label{font:700 12px var(--sans);letter-spacing:.06em;text-transform:uppercase;color:var(--mute)}
.btn-copy-content{display:inline-flex;align-items:center;gap:6px;background:none;border:1px solid var(--line);border-radius:999px;padding:4px 12px;font:600 12px var(--sans);color:var(--mute);cursor:pointer;transition:all .2s}
.btn-copy-content:hover{color:var(--ink);border-color:var(--ink)}
.piece-reader{background:#fff;border:1px solid var(--line);border-radius:20px;padding:28px 32px;font:400 1.1rem/1.85 var(--serif);color:var(--ink);word-break:break-word;box-shadow:0 4px 16px rgba(11,11,12,.03)}
.piece-reader:not(.is-rich){white-space:pre-wrap}
.piece-reader.is-poem{font-size:1.15rem;line-height:1.95;letter-spacing:-.01em;padding:32px 40px}
.piece-reader p{margin-bottom:16px}
.piece-reader figure{margin:24px 0;max-width:100%}
.piece-reader figure img{display:block;max-width:100%;height:auto;border-radius:12px;border:1px solid var(--line)}
.piece-reader figure.align-center{margin-left:auto;margin-right:auto;text-align:center}
.piece-reader figure.align-center img{margin:0 auto}
.piece-reader figure.align-left{float:left;margin:8px 20px 14px 0;max-width:48%}
.piece-reader figure.align-right{float:right;margin:8px 0 14px 20px;max-width:48%}
.piece-reader figcaption{font-size:13px;color:var(--mute);margin-top:6px;font-style:italic;text-align:center}
.piece-reader h2{font:700 1.5rem/1.2 var(--display);margin:24px 0 10px;color:var(--ink)}
.piece-reader h3{font:700 1.25rem/1.25 var(--display);margin:20px 0 8px;color:var(--ink)}
.piece-reader blockquote{border-left:3px solid var(--accent);padding:10px 18px;margin:18px 0;background:var(--alt);font-style:italic;border-radius:0 10px 10px 0}
.piece-reader ul,.piece-reader ol{padding-left:24px;margin-bottom:16px}
.piece-reader hr{border:none;border-top:1px dashed var(--line);margin:24px 0}
.piece-reader .img-inline-tools{display:none !important}
.sub-modal-history-section{background:var(--alt);border:1px solid var(--line);border-radius:16px;padding:20px 24px;margin-bottom:12px}
.history-title{font:700 1rem var(--display);letter-spacing:-.02em;margin:0 0 16px;display:flex;align-items:center;gap:8px}
.history-timeline{display:grid;gap:14px;position:relative;padding-left:22px}
.history-timeline::before{content:"";position:absolute;left:7px;top:6px;bottom:6px;width:2px;background:var(--line)}
.ht-entry{position:relative}
.ht-entry::before{content:"";position:absolute;left:-22px;top:5px;width:10px;height:10px;border-radius:50%;background:var(--accent);border:2px solid #fff;box-shadow:0 0 0 1px var(--accent)}
.ht-entry.ht-resubmit::before{background:#16a34a;box-shadow:0 0 0 1px #16a34a}
.ht-entry.ht-return::before{background:#dc2626;box-shadow:0 0 0 1px #dc2626}
.ht-action{font:600 13px var(--sans);color:var(--ink);display:block}
.ht-note{font:italic 400 14px var(--serif);color:#333;margin:3px 0}
.ht-meta{font-size:12px;color:var(--mute)}
.sub-modal-footer{padding:16px 28px;border-top:1px solid var(--line);background:#fff;display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
.sm-footer-left{display:flex;align-items:center;gap:10px;flex-wrap:wrap}

/* ── Mobile Optimizations for View Work Modal and Action Buttons ── */
@media (max-width:640px){
  .sub-modal-backdrop{padding:10px}
  .sub-modal-card{border-radius:18px;max-height:94vh}
  .sub-modal-header{padding:14px 16px;gap:10px}
  .sub-modal-badges{gap:5px;margin-bottom:6px}
  .sub-modal-badges .sub-badge{font-size:11px;padding:2px 8px;gap:4px}
  .sub-modal-title{font-size:1.25rem!important;line-height:1.22!important;margin:0 0 4px;letter-spacing:-.03em}
  .sub-modal-date{font-size:12px;gap:4px}
  .sub-modal-header .sub-status{padding:3px 9px;font-size:11px;gap:4px}
  .sub-modal-close{width:32px;height:32px}
  .sub-modal-close svg{width:16px;height:16px}
  .sub-modal-body{padding:14px 16px}
  .sub-modal-author-strip{padding:10px 12px;gap:10px;margin-bottom:16px;border-radius:12px}
  .sm-avatar{width:30px;height:30px;font-size:11px}
  .sm-author-meta b{font-size:13px;line-height:1.3}
  .sm-author-meta span{font-size:11.5px;line-height:1.35}
  .sub-modal-img-box{max-height:200px;margin-bottom:16px;border-radius:12px}
  .sub-modal-feedback-box{padding:12px 14px;margin-bottom:14px;border-radius:12px}
  .sm-feedback-head{gap:6px;margin-bottom:4px}
  .sm-feedback-head strong{font-size:11px}
  .sm-feedback-content{font-size:.92rem;line-height:1.5}
  .sub-modal-status-note{padding:10px 12px;margin-bottom:14px;font-size:12.5px;border-radius:10px;gap:8px}
  .content-header-strip{margin-bottom:8px}
  .ch-label{font-size:11px}
  .btn-copy-content{padding:3px 9px;font-size:11px}
  .piece-reader{padding:16px 18px;font-size:.96rem;line-height:1.65;border-radius:14px}
  .piece-reader.is-poem{padding:16px 18px;font-size:.98rem;line-height:1.7}
  .piece-reader p{margin-bottom:12px}
  .piece-reader h2{font-size:1.25rem;margin:16px 0 8px}
  .piece-reader h3{font-size:1.1rem;margin:12px 0 6px}
  .piece-reader blockquote{padding:8px 12px;margin:12px 0;font-size:.95rem}
  .sub-modal-history-section{padding:12px 14px;margin-bottom:10px;border-radius:12px}
  .history-title{font-size:.9rem;margin-bottom:12px}
  .ht-action{font-size:12px}
  .ht-note{font-size:12.5px}
  .ht-meta{font-size:11px}
  .sub-modal-footer{padding:10px 14px;gap:8px;display:flex;flex-wrap:wrap;justify-content:flex-end;align-items:center}
  .sm-footer-left{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-right:auto}
  .sub-modal-footer .btn{min-height:34px!important;height:34px!important;padding:6px 13px!important;font-size:12.5px!important;font-weight:600!important;border-radius:999px!important;gap:5px!important;box-sizing:border-box}
  .sub-modal-footer .btn svg{width:13px!important;height:13px!important;flex:none}
  #modalDismissBtn{flex:none;margin-left:auto}
  .sub-card-actions{padding:10px 16px;gap:8px}
  .btn-view-sub, .btn-edit-sub, .btn-live-sub{padding:6px 12px;font-size:12px;gap:5px}
  .btn-view-sub svg, .btn-edit-sub svg, .btn-live-sub svg{width:13px;height:13px}
}

/* Empty state */
.empty-state{text-align:center;padding:70px 40px;border:1px dashed var(--line);border-radius:24px;background:var(--alt)}
.empty-state .es-icon{font-size:2.5rem;margin-bottom:14px}
.empty-state h3{font:700 1.6rem var(--display);letter-spacing:-.03em;margin-bottom:8px}
.empty-state p{color:var(--mute);max-width:36ch;margin:0 auto 20px;font-size:14px}

/* Alert */
.mc-err{background:#fef2f2;border:1px solid #fecaca;border-radius:16px;padding:16px 20px;margin-bottom:24px;color:#991b1b}
.mc-err b{display:block;margin-bottom:6px}
.mc-err ul{padding-left:18px;margin:0;display:grid;gap:4px}
.hp{position:absolute;left:-9999px;height:0;overflow:hidden}

/* Image Preview Box in Submit/Resubmit Form */
.image-preview-card{display:flex;align-items:center;gap:16px;padding:14px 18px;border:1px solid var(--line);border-radius:16px;margin-bottom:14px;background:#fff;box-shadow:0 4px 14px rgba(11,11,12,.03);transition:opacity .2s,border-color .2s}
.image-preview-thumb{width:88px;height:88px;border-radius:12px;border:1px solid var(--line);overflow:hidden;flex:none;background:#f5f5f7;display:grid;place-items:center}
.image-preview-thumb img{width:100%;height:100%;object-fit:cover;display:block}
.image-preview-info{flex:1;min-width:0}
.image-preview-info .badge-tag{display:inline-flex;align-items:center;gap:6px;font:600 11px var(--sans);letter-spacing:.05em;text-transform:uppercase;color:#15803d;background:#f0fdf4;border:1px solid #bbf7d0;padding:3px 10px;border-radius:999px;margin-bottom:6px}
.image-preview-info p{margin:0 0 6px;font-size:13px;color:var(--mute);line-height:1.4}
.image-preview-remove{display:inline-flex;align-items:center;gap:7px;font:600 13px var(--sans);color:#dc2626;cursor:pointer;user-select:none}
.image-preview-remove input{cursor:pointer;accent-color:#dc2626;width:15px;height:15px}
.new-image-alert{background:#eff6ff;border-color:#bfdbfe}
.new-image-alert .image-preview-thumb{border-color:#bfdbfe}
.new-image-alert .badge-tag{color:#1e40af;background:#dbeafe;border-color:#bfdbfe}

@media(max-width:860px){
  .mc-form{grid-template-columns:1fr}
  .erp-banner{flex-direction:column;margin:20px 0 0}
  .erp-field{flex:none;width:100%;min-height:auto;padding:13px 18px;border-right:none;border-bottom:1px solid var(--line)}
  .erp-field:last-child{border-bottom:none}
  .mc-tabs{display:flex;flex-direction:column;width:100%;gap:10px}
  .mc-tab{width:100%;flex:none;justify-content:center;padding:12px 20px}
}

/* ── AWIS Rich Text Editor ────────────────────────────────────────────── */
.editor-mode-badge{display:inline-flex;align-items:center;gap:6px;font:600 11px var(--sans);letter-spacing:.05em;text-transform:uppercase;color:var(--accent);background:#f0f7ff;border:1px solid #d0e2ff;padding:3px 10px;border-radius:999px}
.awis-editor-container{display:flex;flex-direction:column;border:1px solid var(--line);border-radius:18px;overflow:visible;background:#fff;transition:border-color .2s,box-shadow .2s;box-shadow:0 4px 16px rgba(11,11,12,.03);margin-top:2px}
.awis-editor-container:focus-within{border-color:var(--accent);box-shadow:0 0 0 3px rgba(26,83,135,.12)}
.awis-editor-container.is-invalid{border-color:#dc2626!important;box-shadow:0 0 0 3px rgba(220,38,38,.12)!important}
.awis-editor-container.is-valid{border-color:#16a34a!important}
.awis-editor-container.is-dragover{border-color:var(--accent)!important;background:#f8fbff!important}

.editor-toolbar{display:flex;align-items:center;gap:4px;padding:8px 12px;background:var(--alt);border-bottom:1px solid var(--line);border-radius:17px 17px 0 0;flex-wrap:wrap;user-select:none;position:sticky;top:78px;z-index:30;flex:none;margin:0}
.tb-group{display:inline-flex;align-items:center;gap:3px}
.tb-sep{width:1px;height:20px;background:var(--line);margin:0 6px}
.tb-btn{background:#fff;border:1px solid var(--line);border-radius:8px;padding:5px 9px;font:600 13px var(--sans);color:var(--ink);cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:5px;min-width:30px;height:30px;transition:all .15s}
.tb-btn:hover{background:var(--alt);border-color:var(--ink)}
.editor-toolbar .tb-select{background:#fff;border:1px solid var(--line);border-radius:8px;padding:0 8px;font:600 13px/28px var(--sans);color:var(--ink);cursor:pointer;width:auto;min-width:72px;height:30px;outline:none;transition:all .15s}
.editor-toolbar .tb-select:hover,.editor-toolbar .tb-select:focus{background:var(--alt);border-color:var(--ink)}
.tb-btn.active{background:var(--ink);color:#fff;border-color:var(--ink)}
.tb-btn-img{background:#fff;border-color:var(--line);color:var(--accent);font-weight:600;padding:5px 12px}
.tb-btn-img:hover{background:var(--accent);color:#fff;border-color:var(--accent)}

.editor-surface{flex:1;min-height:460px;max-height:850px;resize:vertical;overflow-y:auto;padding:20px 24px 64px 24px;font:400 1.12rem/1.8 var(--serif);color:var(--ink);outline:none;word-break:break-word;background:#fff;border-radius:0 0 17px 17px;cursor:text;box-sizing:border-box}
.editor-surface:empty::before{content:attr(placeholder);color:#888899;pointer-events:none;font-style:italic;display:block}
.editor-surface p, .editor-surface div{margin:0 0 16px;line-height:1.8;min-height:1.4em}
.editor-surface p:last-child, .editor-surface div:last-child{margin-bottom:0}
.editor-surface h2{font:700 1.5rem/1.25 var(--display);letter-spacing:-.03em;margin:24px 0 10px;color:var(--ink)}
.editor-surface h3{font:700 1.25rem/1.3 var(--display);letter-spacing:-.02em;margin:18px 0 8px;color:var(--ink)}
.editor-surface blockquote{border-left:3px solid var(--accent);margin:18px 0;padding:10px 18px;font-style:italic;background:var(--alt);border-radius:0 10px 10px 0}
.editor-surface ul,.editor-surface ol{padding-left:26px;margin:10px 0 16px;font-weight:400}
.editor-surface li{margin-bottom:6px;font-weight:400}
.editor-surface hr{border:none;border-top:1px dashed var(--line);margin:24px 0}

/* Inline article images inside editor and reader */
.article-inline-img{margin:24px 0;text-align:center;position:relative;display:block;max-width:100%;clear:both}
.article-inline-img img{max-width:100%;height:auto;border-radius:14px;border:1px solid var(--line);display:block;margin:0 auto;box-shadow:0 4px 14px rgba(11,11,12,.04);transition:transform .2s}
.article-inline-img figcaption{font:italic 400 13px var(--serif);color:var(--mute);margin-top:8px;text-align:center;display:block}
.article-inline-img.align-left{float:left;margin:12px 24px 18px 0;max-width:48%;text-align:left}
.article-inline-img.align-left img{margin:0}
.article-inline-img.align-right{float:right;margin:12px 0 18px 24px;max-width:48%;text-align:right}
.article-inline-img.align-right img{margin:0}
.article-inline-img .img-inline-tools{position:absolute;top:10px;right:10px;display:none;gap:6px;background:rgba(255,255,255,.95);border:1px solid var(--line);border-radius:999px;padding:3px 8px;box-shadow:0 4px 10px rgba(0,0,0,.08);z-index:10}
.article-inline-img:hover .img-inline-tools{display:inline-flex}
.btn-img-tool{background:none;border:none;cursor:pointer;font:600 12px var(--sans);padding:3px 7px;border-radius:6px;transition:background .15s}
.btn-img-tool:hover{background:#fee2e2;color:#b91c1c}

/* ── Inline Image Insertion Modal ──────────────────────────────────────── */
.editor-img-modal-backdrop{position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(11,11,12,.6);-webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px);z-index:999999;display:none;place-items:center;padding:20px;opacity:0;transition:opacity .2s ease}
.editor-img-modal-backdrop.is-open{display:grid;opacity:1}
.editor-img-modal-card{background:#fff;border:1px solid var(--line);border-radius:24px;box-shadow:0 25px 60px rgba(11,11,12,.2);max-width:540px;width:100%;padding:28px 32px;animation:slideUp .25s cubic-bezier(.16,1,.3,1)}
.eim-header{display:flex;align-items:center;gap:14px;margin-bottom:20px}
.eim-icon{font-size:1.5rem;width:44px;height:44px;border-radius:50%;background:#eff6ff;border:1px solid #bfdbfe;color:var(--accent);display:grid;place-items:center;flex:none}
.eim-tabs{display:flex;background:var(--alt);border:1px solid var(--line);border-radius:999px;padding:3px;margin-bottom:16px}
.eim-tab{flex:1;padding:8px 14px;font:600 13px var(--sans);background:transparent;border:none;cursor:pointer;border-radius:999px;transition:all .15s;color:var(--mute)}
.eim-tab.active{background:#fff;color:var(--ink);box-shadow:0 2px 8px rgba(0,0,0,.06)}
.eim-dropzone{position:relative;border:2px dashed #bfdbfe;border-radius:16px;padding:26px 20px;text-align:center;background:#f8fbff;cursor:pointer;display:flex;flex-direction:column;align-items:center;gap:8px;transition:all .2s ease}
.eim-dropzone:hover,.eim-dropzone.is-dragover{background:#eff6ff;border-color:#3b82f6}
.eim-dropzone-icon{width:46px;height:46px;border-radius:12px;background:#dbeafe;color:#2563eb;display:flex;align-items:center;justify-content:center;transition:all .2s ease}
.eim-dropzone-title{font-size:.95rem;color:var(--ink);display:block;font-weight:600}
.eim-dropzone-sub{font-size:.82rem;color:var(--mute);display:block}
.eim-dropzone.is-error{border:2px dashed #ef4444!important;background:#fef2f2!important;border-color:#ef4444!important}
.eim-dropzone.is-error .eim-dropzone-icon{background:#fee2e2!important;color:#dc2626!important}
.eim-dropzone.is-error .eim-dropzone-title{color:#b91c1c!important;font-weight:700!important}
.eim-dropzone.is-error .eim-dropzone-sub{color:#dc2626!important;font-weight:500!important}
.eim-dropzone.is-success{border:2px solid #22c55e!important;background:#f0fdf4!important}
.eim-dropzone.is-success .eim-dropzone-icon{background:#dcfce7!important;color:#16a34a!important}
.eim-dropzone.is-success .eim-dropzone-title{color:#15803d!important;font-weight:700!important}
.eim-dropzone.is-success .eim-dropzone-sub{color:#16a34a!important}
.cover-dropzone{position:relative;border:2px dashed #bfdbfe;border-radius:16px;background:#f8fbff;padding:24px 20px;text-align:center;cursor:pointer;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;transition:all .2s ease;margin-bottom:10px}
.cover-dropzone:hover,.cover-dropzone.is-dragover{background:#eff6ff;border-color:#3b82f6}
.cover-dropzone-input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer;z-index:3}
.cover-dropzone-content{display:flex;flex-direction:column;align-items:center;gap:8px;pointer-events:none}
.cover-dropzone-icon{width:46px;height:46px;border-radius:12px;background:#dbeafe;color:#2563eb;display:flex;align-items:center;justify-content:center;transition:all .2s ease}
.cover-dropzone-title{font-size:.95rem;color:var(--ink);display:block;font-weight:600}
.cover-dropzone-sub{font-size:.82rem;color:var(--mute);display:block}
.cover-dropzone.is-error{border:2px dashed #ef4444!important;background:#fef2f2!important;border-color:#ef4444!important}
.cover-dropzone.is-error .cover-dropzone-icon{background:#fee2e2!important;color:#dc2626!important}
.cover-dropzone.is-error .cover-dropzone-title{color:#b91c1c!important;font-weight:700!important}
.cover-dropzone.is-error .cover-dropzone-sub{color:#dc2626!important;font-weight:500!important}
.cover-dropzone.is-success{border:2px solid #22c55e!important;background:#f0fdf4!important}
.cover-dropzone.is-success .cover-dropzone-icon{background:#dcfce7!important;color:#16a34a!important}
.cover-dropzone.is-success .cover-dropzone-title{color:#15803d!important;font-weight:700!important}
.cover-dropzone.is-success .cover-dropzone-sub{color:#16a34a!important}
.eim-align-options{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:6px}
.eim-align-opt{display:flex;align-items:center;gap:7px;padding:8px 12px;border:1px solid var(--line);border-radius:10px;cursor:pointer;font:600 13px var(--sans);background:#fff;transition:background .15s}
.eim-align-opt:hover{background:var(--alt)}
.eim-align-opt input{accent-color:var(--accent)}
.eim-footer{display:flex;justify-content:flex-end;align-items:center;gap:10px;margin-top:24px}

/* In Piece Reader Modal */
.piece-reader img{max-width:100%;height:auto;border-radius:12px;border:1px solid var(--line);display:block;margin:18px auto}
.piece-reader figure{margin:24px 0;text-align:center}
.piece-reader figure.align-left{float:left;margin:10px 22px 14px 0;max-width:48%}
.piece-reader figure.align-right{float:right;margin:10px 0 14px 22px;max-width:48%}
.piece-reader figcaption{font:italic 400 13px var(--serif);color:var(--mute);margin-top:8px}
.piece-reader .img-inline-tools{display:none!important}
</style>

<main class="wrap">

  <!-- My Corner header -->
  <div class="mc-header">
    <div>
      <h1>My Corner</h1>
      <p class="lead">Submit your work and track its progress with your coordinator.</p>
    </div>
    <div class="student-chip">
      <div class="mc-avatar-big" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($stu['name'], 0, 1))) ?></div>
      <div class="mc-student-info">
        <b><?= e($stu['name']) ?></b>
        <span><?= e($stu['year']) ?></span>
        <a class="mc-logout" href="mycorner?logout=1">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
          Log out
        </a>
      </div>
    </div>
  </div>

  <!-- ERP auto-filled fields banner -->
  <div class="erp-banner" role="region" aria-label="ERP information (read-only)">
    <div class="erp-field">
      <label>Full Name</label>
      <strong><?= e($stu['name']) ?></strong>
    </div>
    <div class="erp-field">
      <label>Institution</label>
      <strong><?= e($stu['institution']) ?></strong>
    </div>
    <div class="erp-field">
      <label>Program</label>
      <strong><?= e($stu['program']) ?></strong>
    </div>
    <div class="erp-field">
      <label>Grade</label>
      <strong><?= e($stu['year']) ?></strong>
    </div>
    <div class="erp-field">
      <label>Academic Year</label>
      <?php
        $now = (int) date('n');
        $yr  = (int) date('Y');
        $acYr = ($now >= 6) ? $yr . '–' . ($yr + 1) : ($yr - 1) . '–' . $yr;
      ?>
      <strong><?= e($acYr) ?></strong>
    </div>
  </div>

  <div class="erp-note">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
    These details are pulled automatically from the ERP system and cannot be edited. Contact the office if they are incorrect.
  </div>

  <!-- Tabs -->
  <div class="mc-tabs" role="tablist" aria-label="My Corner sections">
    <a class="mc-tab <?= $active_tab === 'submit' ? 'active' : '' ?>"
       href="mycorner?tab=submit" role="tab" id="tab-submit"
       aria-selected="<?= $active_tab === 'submit' ? 'true' : 'false' ?>">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
      <?= ($editing_id !== '' && ($editing_sub['status'] ?? '') === 'Needs Revision') ? 'Edit Revision' : (($editing_id !== '' && ($editing_sub['status'] ?? '') === 'Draft') ? 'Edit Draft' : (($editing_id !== '') ? 'Edit Submission' : 'Submit New Work')) ?>
    </a>
    <a class="mc-tab <?= $active_tab === 'drafts' ? 'active' : '' ?>"
       href="mycorner?tab=drafts" role="tab" id="tab-drafts"
       aria-selected="<?= $active_tab === 'drafts' ? 'true' : 'false' ?>">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
      Drafts
      <?php if (!empty($my_drafts)): ?>
        <span class="tab-count"><?= count($my_drafts) ?></span>
      <?php endif; ?>
    </a>
    <a class="mc-tab <?= $active_tab === 'submissions' ? 'active' : '' ?>"
       href="mycorner?tab=submissions" role="tab" id="tab-subs"
       aria-selected="<?= $active_tab === 'submissions' ? 'true' : 'false' ?>">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
      My Submissions
      <?php if ($my_submissions): ?>
        <span class="tab-count"><?= count($my_submissions) ?></span>
      <?php endif; ?>
    </a>
    <a class="mc-tab <?= $active_tab === 'comments' ? 'active' : '' ?>"
       href="mycorner?tab=comments" role="tab" id="tab-comments"
       aria-selected="<?= $active_tab === 'comments' ? 'true' : 'false' ?>">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
      Comments
      <?php if ($comments_count > 0): ?>
        <span class="tab-count"><?= $comments_count ?></span>
      <?php endif; ?>
    </a>
  </div>

  <!-- ── TAB 1: Submit New Work / Edit Revision ───────────────────────────── -->
  <div class="mc-panel <?= $active_tab === 'submit' ? 'active' : '' ?>" id="panel-submit" role="tabpanel" aria-labelledby="tab-submit">

    <?php if ($edit_req_error !== ''): ?>
      <div class="mc-err" role="alert" style="margin-bottom:18px"><?= e($edit_req_error) ?></div>
    <?php endif; ?>
    <?php if ($edit_req_success !== ''): ?>
      <div class="sub-success-banner" role="status" style="margin-bottom:18px">
        <div class="ssb-icon">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#06d6a0" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        </div>
        <div class="ssb-text">
          <h3>Edit Request Submitted</h3>
          <p><?= e($edit_req_success) ?></p>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($submit_success): ?>
      <div class="sub-success">
        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#06d6a0" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        <h2><?= $is_revision_done ? 'Revision resubmitted!' : (!empty($saved_edit_id) ? 'Submission updated!' : 'Work submitted!') ?></h2>
        <p>Your piece has been sent and is now <strong>Waiting for coordinator review</strong>.</p>
        <a class="btn" href="mycorner?tab=submissions">View My Submissions &nbsp;→</a>
      </div>
    <?php else: ?>

    <?php if ($editing_id !== '' && $editing_sub):
      $is_rev_edit   = (($editing_sub['status'] ?? '') === 'Needs Revision');
      $is_draft_edit = (($editing_sub['status'] ?? '') === 'Draft');
    ?>
      <div class="revision-banner <?= $is_rev_edit ? '' : ($is_draft_edit ? 'revision-banner-draft' : 'revision-banner-edit') ?>">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
          <div>
            <span class="banner-pill <?= $is_rev_edit ? 'banner-revision' : ($is_draft_edit ? 'banner-draft-pill' : 'banner-edit-pill') ?>">
              <?= $is_rev_edit ? 'Revision Requested' : ($is_draft_edit ? '✦ Draft in Progress' : 'Editing Submission') ?>
            </span>
            <h3 style="margin-top:6px"><?= $is_rev_edit ? 'Revising: ' : ($is_draft_edit ? 'Draft: ' : 'Editing: ') ?><?= e($editing_sub['title'] ?: 'Untitled Draft') ?></h3>
          </div>
          <a href="<?= $is_draft_edit ? 'mycorner?tab=drafts' : 'mycorner?tab=submissions' ?>" class="btn line" style="padding:6px 14px;font-size:.84rem">✕ <?= $is_draft_edit ? 'Close draft' : 'Cancel editing' ?></a>
        </div>
        <?php if (!empty($editing_sub['feedback'])): ?>
          <div class="banner-feedback-quote">
            <strong>Coordinator feedback:</strong> “<?= e($editing_sub['feedback']) ?>”
          </div>
        <?php endif; ?>
        <p style="font-size:.9rem;color:var(--mute);margin-top:8px">
          <?= $is_rev_edit ? 'Make your improvements below and resubmit when ready.' : ($is_draft_edit ? 'Continue writing your draft below. You can save updates anytime or submit for review when finished.' : 'Update your title, category, content, or cover image below and click Save Changes.') ?>
        </p>
      </div>
    <?php endif; ?>

    <?php if ($needs_consent): ?>
      <div class="consent-note" role="status">
        <h2>One step before you can submit</h2>
        <p>Because you’re under 18, we need a parental consent form signed by your parent or guardian. Hand it in at your institution office. Once they mark it as received, the Submit button below will work. You can still write and save your work as a draft in the meantime.</p>
      </div>
    <?php endif; ?>

    <?php if ($submit_error): ?>
      <div class="mc-err" role="alert">
        <b>Please fix the following:</b>
        <ul><?php foreach ($submit_error as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>

    <div class="mc-form">
      <div class="mc-form-main">
        <form method="post" action="mycorner?tab=submit<?= $editing_id !== '' ? '&edit=' . urlencode($editing_id) : '' ?>" enctype="multipart/form-data" novalidate>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="submit_work">
          <?php if ($editing_id !== ''): ?>
            <input type="hidden" name="editing_id" value="<?= e($editing_id) ?>">
          <?php endif; ?>
          <div class="hp" aria-hidden="true"><label>Leave blank <input name="website2" tabindex="-1" autocomplete="off"></label></div>

          <div class="field" id="field-title-wrap">
            <label for="wk-title">
              Title <span style="color:#d62e63">*</span>
            </label>
            <input id="wk-title" name="title" value="<?= e($old['title'] ?? '') ?>" placeholder="Give your work a title" required>
            <div class="field-feedback" id="feedback-wk-title" aria-live="polite"></div>
          </div>

          <div class="field" id="field-category-wrap">
            <label for="wk-category">
              Category <span style="color:#d62e63">*</span>
            </label>
            <select id="wk-category" name="category" required>
              <option value="">Choose a category</option>
              <?php foreach ($categories as $cat): ?>
                <option <?= ($old['category'] ?? '') === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="field-feedback" id="feedback-wk-category" aria-live="polite"></div>
          </div>

          <div class="field" id="field-content-wrap">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
              <label for="wk-editor" style="margin:0">
                Content &amp; Article Body <span style="color:#d62e63">*</span>
              </label>
              <span class="editor-mode-badge">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                Rich Text Editor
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
                if (!empty($old['content'])) {
                  if (awis_is_html($old['content'])) {
                    echo awis_clean_html($old['content']);
                  } else {
                    $paras = preg_split('/\n\s*\n/', trim($old['content']));
                    foreach ($paras as $p) {
                      echo '<p>' . nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8')) . '</p>';
                    }
                  }
                }
              ?></div>

              <!-- Hidden Real Form Textarea for POST submission -->
              <textarea id="wk-content" name="content" style="display:none"><?= htmlspecialchars($old['content'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>

            <!-- Hidden File Input for Image Upload via Toolbar -->
            <input type="file" id="inlineImgPicker" accept="image/jpeg,image/png,image/gif,image/webp" style="display:none">

            <div class="field-feedback" id="feedback-wk-content" aria-live="polite"></div>
            <div class="content-meta-bar">
              <small class="field-hint" style="margin:0">
                Press <kbd style="background:#eee;border:1px solid #ccc;padding:1px 5px;border-radius:4px;font-size:.8rem">Enter</kbd> for a new paragraph (or to exit a quote/list). Click the space below any quote to continue writing.
              </small>
              <div class="content-counter" id="contentCounter">
                <span id="charCount">0</span> chars · <span id="wordCount">0</span> words · <span id="imgCount">0</span> images (min. 30 chars required)
              </div>
            </div>
          </div>

          <div class="field">
            <label for="wk-image">Cover Image <span style="color:#e53e3e;font-weight:700">*</span> <small style="color:#b91c1c;font-weight:600">(Mandatory · JPG, PNG, GIF, WebP · max 2 MB)</small></label>

            <?php if (!empty($existing_image)): ?>
              <div class="image-preview-card current-image-box" id="current-image-card">
                <div class="image-preview-thumb">
                  <img src="<?= e($existing_image) ?>" alt="Current cover image">
                </div>
                <div class="image-preview-info">
                  <span class="badge-tag">✓ Currently Attached Cover Image</span>
                  <p>This image is currently attached to your piece. Leave the file picker empty below to keep it, or choose a new file to replace it.</p>
                  <label class="image-preview-remove">
                    <input type="checkbox" name="remove_current_image" value="1" id="remove-img-chk">
                    <span>Remove current image (a new replacement image must be selected)</span>
                  </label>
                </div>
              </div>
            <?php endif; ?>

            <div class="image-preview-card new-image-alert" id="new-img-preview-box" style="display:none">
              <div class="image-preview-thumb">
                <img id="new-img-preview" src="" alt="New cover image preview">
              </div>
              <div class="image-preview-info">
                <span class="badge-tag">New Image Selected</span>
                <p id="new-img-name" style="color:var(--ink);font-weight:700;margin:0"></p>
                <small style="color:var(--mute)">This new image will be your piece's cover image when submitted.</small>
              </div>
            </div>

            <div class="cover-dropzone" id="coverDropzone">
              <input id="wk-image" name="image" type="file" accept="image/jpeg,image/png,image/gif,image/webp" class="cover-dropzone-input" aria-describedby="feedback-wk-image">
              <div class="cover-dropzone-content" id="coverDropzoneContent">
                <div class="cover-dropzone-icon" id="coverDropzoneIcon">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                </div>
                <div class="cover-dropzone-body">
                  <strong class="cover-dropzone-title" id="coverDropzoneTitle">Choose a cover image or drag &amp; drop here</strong>
                  <span class="cover-dropzone-sub" id="coverDropzoneSub">JPG, PNG, GIF, WebP · Max 2 MB</span>
                </div>
              </div>
            </div>
            <div class="field-feedback" id="feedback-wk-image" aria-live="polite"></div>
            <?php if (!empty($existing_image)): ?>
              <input type="hidden" name="existing_image" value="<?= e($existing_image) ?>">
            <?php endif; ?>
          </div>

          <input type="hidden" name="submit_action" id="submitActionInput" value="submit_for_review">

          <div class="submit-action-bar">
            <button class="btn" type="submit" name="submit_action" value="submit_for_review" id="submitWorkBtn" style="padding:17px 34px;font-size:1.05rem"<?= $needs_consent ? ' disabled aria-describedby="consent-why"' : '' ?>>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
              <?= ($editing_id !== '' && ($editing_sub['status'] ?? '') === 'Needs Revision') ? 'Save and Resubmit Revision &nbsp;→' : (($editing_id !== '' && ($editing_sub['status'] ?? '') !== 'Draft') ? 'Save Changes &nbsp;→' : 'Submit for Review &nbsp;→') ?>
            </button>

            <?php
            $init_has_content = !empty($old['content']) && (trim(preg_replace('/[\s\x{00a0}\x{200b}]+/u', ' ', html_entity_decode(strip_tags($old['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) !== '' || strpos($old['content'], '<img') !== false);
            ?>
            <button class="btn line btn-save-draft<?= !$init_has_content ? ' btn-draft-disabled' : '' ?>" type="submit" name="submit_action" value="save_draft" id="saveDraftBtn" formnovalidate<?= !$init_has_content ? ' aria-disabled="true"' : '' ?>>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
              Save as Draft
            </button>
          </div>
          <?php if ($needs_consent): ?>
            <p id="consent-why" style="margin-top:10px;color:var(--mute)">Submitting opens once your consent form is received. You can still write and click <strong>Save as Draft</strong> in the meantime.</p>
          <?php endif; ?>
        </form>
      </div>

      <aside class="mc-tips">
        <h3>Before you submit</h3>
        <ul>
          <li>Read your work aloud once — you will hear what to fix.</li>
          <li>Make sure your title reflects what you wrote.</li>
          <li>Short is fine. A great four-line poem beats a tired page.</li>
          <li>Not finished? Keep writing, or click <strong>Save as Draft</strong> to resume later.</li>
          <li>Do not include personal phone numbers or addresses.</li>
        </ul>
        <p>After submission, your coordinator will review it and may ask for revisions before publishing.</p>
      </aside>
    </div>

    <?php endif; ?>
  </div>

  <!-- ── TAB 2: Drafts ─────────────────────────────────────────────────────── -->
  <div class="mc-panel <?= $active_tab === 'drafts' ? 'active' : '' ?>" id="panel-drafts" role="tabpanel" aria-labelledby="tab-drafts">

    <?php if ($submit_success && $is_draft_saved): ?>
      <div class="sub-success-banner" role="status">
        <div class="ssb-icon">
          <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#06d6a0" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        </div>
        <div class="ssb-text">
          <h3>Draft saved successfully!</h3>
          <p>Your piece has been saved to your drafts. You can resume editing and submit it whenever you're ready.</p>
        </div>
      </div>
    <?php elseif ($draft_deleted): ?>
      <div class="sub-success-banner" role="status">
        <div class="ssb-icon">
          <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#06d6a0" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        </div>
        <div class="ssb-text">
          <h3>Draft deleted</h3>
          <p>The draft has been permanently removed from your drafts.</p>
        </div>
      </div>
    <?php endif; ?>

    <?php if (empty($my_drafts)): ?>
      <div class="empty-state">
        <div class="es-icon">📝</div>
        <h3>No drafts saved yet</h3>
        <p>Save your unfinished pieces as drafts so you can come back and edit them later before submitting.</p>
        <a class="btn" href="mycorner?tab=submit">Start Writing New Piece</a>
      </div>

    <?php else: ?>
      <div style="display:flex;justify-content:space-between;align-items:flex-end;margin-bottom:24px;flex-wrap:wrap;gap:16px">
        <div>
          <h2 style="font:800 1.8rem var(--display);letter-spacing:-.03em;margin:0 0 4px">Saved Drafts</h2>
          <p style="color:var(--mute);margin:0">Unfinished pieces saved to edit and submit later. Only you can see these drafts.</p>
        </div>
        <a class="btn line" href="mycorner?tab=submit" style="padding:10px 20px;font-size:.9rem">+ New Writing</a>
      </div>

      <div class="sub-list">
        <?php foreach ($my_drafts as $draft):
          $d_id = (string) ($draft['id'] ?? '');
          $d_title = !empty($draft['title']) ? $draft['title'] : 'Untitled Draft';
          $d_cat = (string) ($draft['category'] ?? '');
          $d_time = isset($draft['time']) ? date('j M Y, g:i a', strtotime($draft['time'])) : '—';
          $d_raw = (string)($draft['content'] ?? '');
          $d_spaced = preg_replace('/<br\s*\/?>/i', ' ', $d_raw);
          $d_spaced = preg_replace('/<\/(p|div|li|blockquote)>/i', ' ', $d_spaced);
          $content_plain = html_entity_decode(strip_tags($d_spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
          $content_plain = trim((string) preg_replace('/[\s\x{00a0}\x{200b}]+/u', ' ', $content_plain));
          $word_count = function_exists('awis_word_count') ? awis_word_count($content_plain) : count(preg_split('/\s+/u', html_entity_decode($content_plain, ENT_QUOTES | ENT_HTML5, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY));
          $char_count = mb_strlen($content_plain);
          $snippet = mb_substr($content_plain, 0, 700) . (mb_strlen($content_plain) > 700 ? '…' : '');

          $d_is_poem = (stripos($d_cat, 'poe') !== false);
          $d_poem_data = ($d_is_poem && $d_raw !== '') ? awis_extract_poem_preview($d_raw, 6) : ['lines' => [], 'has_more' => false];
          $d_poem_lines = $d_poem_data['lines'];
          $d_has_more_poem = $d_poem_data['has_more'];
        ?>
        <article class="sub-card draft-card" id="draft-card-<?= e($d_id) ?>" data-sub-id="<?= e($d_id) ?>">
          <div class="sub-card-top">
            <div style="flex:1;min-width:0">
              <h3 style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <?= e($d_title) ?>
              </h3>
              <div class="meta-row">
                <span class="sub-badge" style="background:#f0f0f5;color:#495057;border:1.5px solid var(--ink)">✦ Draft</span>
                <?php if (!empty($d_cat)): ?>
                  <span class="sub-badge sub-cat-badge"><?= e($d_cat) ?></span>
                <?php endif; ?>
                <span class="sub-badge sub-meta-badge"><?= $word_count ?> words</span>
                <span class="sub-badge sub-meta-badge"><?= $char_count ?> chars</span>
              </div>
            </div>
            <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;flex:none">
              <span class="sub-date">Saved <?= e($d_time) ?></span>
            </div>
          </div>

          <?php $has_draft_img = !empty($draft['image']) && file_exists(__DIR__ . '/' . $draft['image']); ?>
          <div class="sub-card-body-row <?= $has_draft_img ? 'has-img' : 'no-img' ?>">
            <?php if ($has_draft_img): ?>
              <div class="sub-img-wrap">
                <img class="sub-img" src="<?= e($draft['image']) ?>" alt="Draft cover" loading="lazy">
              </div>
            <?php endif; ?>

            <?php if ($d_is_poem && !empty($d_poem_lines)): ?>
              <div class="sub-card-snippet sub-card-snippet--poem">
                <div class="sub-poem-lines">
                  <?php foreach ($d_poem_lines as $d_pl): ?>
                    <span class="sub-poem-line"><?= e($d_pl) ?></span>
                  <?php endforeach; ?>
                  <?php if ($d_has_more_poem): ?>
                    <span class="sub-poem-more" aria-hidden="true">…</span>
                  <?php endif; ?>
                </div>
              </div>
            <?php elseif (!empty($snippet)): ?>
              <div class="sub-card-snippet">
                <p><?= e($snippet) ?></p>
              </div>
            <?php else: ?>
              <div class="sub-card-snippet" style="background:#fafafa;border-style:dashed">
                <p style="color:var(--mute);font-style:italic">No content written yet. Click "Edit Draft" to start writing.</p>
              </div>
            <?php endif; ?>
          </div>

          <div class="sub-card-actions" style="margin-top:16px;padding-top:16px;border-top:1.5px solid var(--line);display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
              <a href="mycorner?tab=submit&edit=<?= urlencode($d_id) ?>" class="btn" style="padding:10px 22px;font-size:.92rem;display:inline-flex;align-items:center;gap:6px">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                Edit &amp; Submit Draft
              </a>
              <button type="button" class="btn line btn-view-sub" data-sub-id="<?= e($d_id) ?>" style="padding:10px 18px;font-size:.9rem;display:inline-flex;align-items:center;gap:6px">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                Preview Draft
              </button>
            </div>

            <form method="post" action="mycorner?tab=drafts" onsubmit="return confirm('Are you sure you want to delete this draft? This cannot be undone.');" style="margin:0">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="delete_draft">
              <input type="hidden" name="draft_id" value="<?= e($d_id) ?>">
              <button type="submit" class="btn line" style="padding:8px 16px;font-size:.84rem;color:#c0392b;border-color:#c0392b;cursor:pointer">
                Delete Draft
              </button>
            </form>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  </div>

  <!-- ── TAB 3: My Submissions ─────────────────────────────────────────────── -->
  <div class="mc-panel <?= $active_tab === 'submissions' ? 'active' : '' ?>" id="panel-submissions" role="tabpanel" aria-labelledby="tab-subs">

    <?php if ($edit_req_error !== ''): ?>
      <div class="mc-err" role="alert" style="margin-bottom:18px"><?= e($edit_req_error) ?></div>
    <?php endif; ?>
    <?php if ($edit_req_success !== ''): ?>
      <div class="sub-success-banner" role="status" style="margin-bottom:18px">
        <div class="ssb-icon">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#06d6a0" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        </div>
        <div class="ssb-text">
          <h3>Edit Request Submitted</h3>
          <p><?= e($edit_req_success) ?></p>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($submit_success): ?>
      <div class="sub-success-banner" role="status">
        <div class="ssb-icon">
          <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#06d6a0" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        </div>
        <div class="ssb-text">
          <h3><?= $is_revision_done ? 'Revision resubmitted successfully!' : (!empty($saved_edit_id) ? 'Submission updated successfully!' : 'Work submitted for review!') ?></h3>
          <p><?= $is_revision_done ? 'Your piece has been updated with your revisions and is now waiting for coordinator review.' : (!empty($saved_edit_id) ? 'Your changes have been saved and sent for coordinator review.' : 'Your piece has been sent and is now waiting for coordinator review.') ?></p>
        </div>
      </div>
    <?php endif; ?>

    <?php if (empty($my_submissions)): ?>
      <div class="empty-state">
        <div class="es-icon">✍️</div>
        <h3>No submissions yet</h3>
        <p>Your submitted works will appear here with their review status and coordinator feedback.</p>
        <a class="btn" href="mycorner?tab=submit">Submit Your First Work</a>
      </div>

    <?php else: ?>
      <div class="sub-list">
        <?php foreach ($my_submissions as $idx => $sub):
          $st  = (string) ($sub['status'] ?? 'Pending Review');
          $cfg = $status_cfg[$st] ?? $status_cfg['Pending Review'];
          $dt  = isset($sub['time']) ? date('j M Y', strtotime($sub['time'])) : '—';
          $sub_id = (string) ($sub['id'] ?? '');
          $s_cat = (string) ($sub['category'] ?? '');
          $sub_raw = (string)($sub['content'] ?? '');
          $sub_spaced = preg_replace('/<br\s*\/?>/i', ' ', $sub_raw);
          $sub_spaced = preg_replace('/<\/(p|div|li|blockquote)>/i', ' ', $sub_spaced);
          $content_plain = html_entity_decode(strip_tags($sub_spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
          $content_plain = trim((string) preg_replace('/[\s\x{00a0}\x{200b}]+/u', ' ', $content_plain));
          $word_count = function_exists('awis_word_count') ? awis_word_count($content_plain) : count(preg_split('/\s+/u', html_entity_decode($content_plain, ENT_QUOTES | ENT_HTML5, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY));
          $read_time = max(1, (int) ceil($word_count / 200));
          $snippet = mb_substr($content_plain, 0, 700) . (mb_strlen($content_plain) > 700 ? '…' : '');
          $has_fb = !empty($sub['feedback']) && $st !== 'Returned by Admin';
          $display_st = ($st === 'Returned by Admin') ? 'Under Review' : $st;

          $is_poem = (stripos($s_cat, 'poe') !== false);
          $poem_data = ($is_poem && $sub_raw !== '') ? awis_extract_poem_preview($sub_raw, 6) : ['lines' => [], 'has_more' => false];
          $poem_preview = $poem_data['lines'];
          $has_more_poem = $poem_data['has_more'];
        ?>
        <article class="sub-card" id="sub-card-<?= e($sub_id) ?>" data-sub-id="<?= e($sub_id) ?>">
          <div class="sub-card-top">
            <div style="flex:1;min-width:0">
              <h3><?= e($sub['title'] ?? 'Untitled') ?></h3>
              <div class="meta-row">
                <?php if (!empty($sub['category'])): ?>
                  <span class="sub-badge sub-cat-badge"><?= e($sub['category']) ?></span>
                <?php endif; ?>
                <span class="sub-badge sub-meta-badge"><?= $word_count ?> words</span>
                <span class="sub-badge sub-meta-badge">~<?= $read_time ?> min read</span>
              </div>
            </div>
            <div style="display:flex;flex-direction:column;align-items:flex-end;gap:8px;flex:none">
              <span class="sub-status" style="background:<?= e($cfg['bg']) ?>;color:<?= e($cfg['color']) ?>">
                <?= $cfg['icon'] ?> &nbsp;<?= e($display_st) ?>
              </span>
              <span class="sub-date"><?= e($dt) ?></span>
            </div>
          </div>

          <?php 
          $s_img = !empty($sub['image']) 
              ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($sub['image']) : $sub['image'])
              : (!empty($sub['image_path']) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($sub['image_path']) : $sub['image_path']) : '');
          ?>
          <div class="sub-card-body-row <?= !empty($s_img) ? 'has-img' : 'no-img' ?>">
            <?php if (!empty($s_img)): ?>
              <div class="sub-img-wrap">
                <img class="sub-img" src="<?= e($s_img) ?>" alt="Cover image for <?= e($sub['title'] ?? '') ?>" loading="lazy">
              </div>
            <?php endif; ?>

            <?php if ($is_poem && !empty($poem_preview)): ?>
              <div class="sub-card-snippet sub-card-snippet--poem">
                <div class="sub-poem-lines">
                  <?php foreach ($poem_preview as $pline): ?>
                    <span class="sub-poem-line"><?= e($pline) ?></span>
                  <?php endforeach; ?>
                  <?php if ($has_more_poem): ?>
                    <span class="sub-poem-more" aria-hidden="true">…</span>
                  <?php endif; ?>
                </div>
              </div>
            <?php elseif (!empty($snippet)): ?>
              <div class="sub-card-snippet">
                <p><?= e($snippet) ?></p>
              </div>
            <?php endif; ?>
          </div>

          <div class="sub-feedback <?= $has_fb ? 'sub-feedback-active' : 'empty' ?>">
            <label>
              <?php if ($has_fb): ?><span class="fb-dot"></span><?php endif; ?>
              Coordinator Feedback
            </label>
            <p><?= $has_fb ? '“' . e($sub['feedback']) . '”' : 'No feedback yet. Check back after your coordinator reviews your work.' ?></p>
          </div>

          <div class="sub-card-actions">
            <div class="sub-actions-left">
              <button type="button" class="btn btn-view-sub" data-sub-id="<?= e($sub_id) ?>" aria-label="View submitted work for <?= e($sub['title'] ?? '') ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                View Work
              </button>
            </div>
            <div class="sub-actions-right">
              <?php if ($st === 'Needs Revision' && $sub_id !== ''): ?>
                <a class="btn btn-edit-sub btn-urgent" href="mycorner?tab=submit&edit=<?= urlencode($sub_id) ?>">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                  Edit &amp; Resubmit
                </a>
              <?php elseif ($sub_id !== '' && awis_can_student_edit($sub)): ?>
                <a class="btn line btn-edit-sub" href="mycorner?tab=submit&edit=<?= urlencode($sub_id) ?>">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                  <?= $st === 'Published' ? 'Edit Piece (Approved)' : 'Edit Work (Approved)' ?>
                </a>
              <?php elseif ($sub_id !== ''):
                $er = awis_get_edit_request($sub_id);
                $er_state = $er['state'] ?? '';
                if ($er_state === 'pending_coordinator'): ?>
                  <span class="sub-badge" style="background:#fefce8;color:#854d0e;border:1px solid #fde68a;padding:8px 14px;border-radius:999px;font-size:12px;font-weight:600">
                    ⏳ Edit Requested · Awaiting Coordinator
                  </span>
                <?php elseif ($er_state === 'pending_admin'): ?>
                  <span class="sub-badge" style="background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe;padding:8px 14px;border-radius:999px;font-size:12px;font-weight:600">
                    ⏳ Coordinator Approved · Awaiting Admin
                  </span>
                <?php else: ?>
                  <?php if ($er_state === 'declined'): ?>
                    <span style="font-size:12px;color:#b91c1c;font-weight:600">Edit request declined</span>
                  <?php endif; ?>
                  <button type="button" class="btn line btn-edit-sub btn-req-edit" data-sub-id="<?= e($sub_id) ?>" data-sub-title="<?= e($sub['title'] ?? 'Untitled') ?>">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                    Request Edit
                  </button>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($st === 'Published' && $sub_id !== ''): ?>
                <a class="btn line btn-live-sub" href="<?= e(function_exists('awis_article_url') ? awis_article_url($sub['title'] ?? '', $sub_id, $sub['category'] ?? '') : ('article/' . urlencode($sub_id))) ?>" target="_blank" rel="noopener">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                  Read Live ↗
                </a>
              <?php endif; ?>
            </div>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- ── SUBMISSION DETAIL VIEW MODAL ────────────────────────────────────── -->
  <div id="subViewModal" class="sub-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="modalSubTitle">
      <div class="sub-modal-card">
        <div class="sub-modal-header">
          <div style="flex:1;min-width:0">
            <div class="sub-modal-badges">
              <span id="modalSubCat" class="sub-badge sub-cat-badge">Poetry</span>
              <span id="modalSubWords" class="sub-badge sub-meta-badge">0 words</span>
              <span id="modalSubTime" class="sub-badge sub-meta-badge">~1 min read</span>
            </div>
            <h2 id="modalSubTitle" class="sub-modal-title">Submission Title</h2>
            <div id="modalSubDate" class="sub-modal-date">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
              <span id="modalSubDateText">Submitted on ...</span>
            </div>
          </div>
          <div style="display:flex;flex-direction:column;align-items:flex-end;gap:12px;flex:none">
            <span id="modalSubStatus" class="sub-status">Pending Review</span>
            <button type="button" class="sub-modal-close" id="closeSubModalBtn" aria-label="Close viewer">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
          </div>
        </div>

        <div class="sub-modal-body">
          <div class="sub-modal-author-strip">
            <div class="sm-avatar"><?= e(mb_strtoupper(mb_substr($stu['name'], 0, 1))) ?></div>
            <div class="sm-author-meta">
              <b><?= e($stu['name']) ?> · <span style="font-weight:400"><?= e($stu['id']) ?></span></b>
              <span><?= e($stu['program']) ?> · <?= e($stu['year']) ?> · <?= e($stu['institution']) ?></span>
            </div>
          </div>

          <div id="modalImgWrap" class="sub-modal-img-box" style="display:none">
            <img id="modalSubImg" src="" alt="Submission cover image">
          </div>

          <div id="modalFeedbackBox" class="sub-modal-feedback-box" style="display:none">
            <div class="sm-feedback-head">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
              <strong>Coordinator Feedback</strong>
            </div>
            <p id="modalFeedbackText" class="sm-feedback-content"></p>
          </div>

          <div id="modalStatusNote" class="sub-modal-status-note">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <span id="modalStatusNoteText">Waiting for coordinator review.</span>
          </div>

          <div class="sub-modal-content-wrap">
            <div class="content-header-strip">
              <span class="ch-label">Submitted Content</span>
              <button type="button" class="btn-copy-content" id="copySubContentBtn" title="Copy text to clipboard">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                <span id="copyBtnText">Copy Text</span>
              </button>
            </div>
            <div id="modalSubContent" class="piece-reader"></div>
          </div>

          <div class="sub-modal-history-section">
            <h4 class="history-title">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
              Submission Timeline &amp; History
            </h4>
            <div id="modalSubHistory" class="history-timeline"></div>
          </div>
        </div>

        <div class="sub-modal-footer">
          <div class="sm-footer-left">
            <a id="modalEditBtn" href="#" class="btn btn-modal-edit">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
              <span id="modalEditBtnText">Edit Submission</span>
            </a>
            <a id="modalLiveBtn" href="#" class="btn line btn-modal-live" target="_blank" rel="noopener" style="display:none">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
              Read Published Article ↗
            </a>
          </div>
          <button type="button" class="btn line" id="modalDismissBtn">Close</button>
        </div>
      </div>
    </div>

  <!-- ── REQUEST EDIT PERMISSION MODAL ─────────────────────────────────── -->
  <div id="requestEditModal" class="unsaved-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="reqEditTitle">
    <div class="unsaved-modal-card">
      <div class="unsaved-header">
        <div class="unsaved-icon" aria-hidden="true" style="background:#eff6ff;border-color:#bfdbfe;color:#1d4ed8">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
        </div>
        <div>
          <h3 id="reqEditTitle">Request Edit Permission</h3>
          <span id="reqEditSubTitle" style="font-size:.85rem;color:var(--mute)">Coordinator &amp; Admin approval required</span>
        </div>
      </div>
      <form method="post" action="mycorner?tab=submissions" id="requestEditForm" style="margin:0">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="request_edit">
        <input type="hidden" name="submission_id" id="reqEditSubId" value="">
        <div class="unsaved-body">
          <div class="unsaved-alert-callout" style="background:#eff6ff;border-color:#bfdbfe;color:#1e40af">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span>Both your coordinator and admin must approve before you can edit this submission.</span>
          </div>
          <label for="reqEditReason" style="display:block;font:600 13px var(--sans);color:var(--ink);margin:14px 0 6px">Reason for editing (optional)</label>
          <textarea id="reqEditReason" name="edit_reason" rows="3" maxlength="500" placeholder="Briefly explain what you want to update..." style="width:100%;padding:10px 14px;border:1px solid var(--line);border-radius:12px;font:14px var(--sans);resize:vertical"></textarea>
        </div>
        <div class="unsaved-actions">
          <button type="button" class="btn-unsaved-stay" id="reqEditCancelBtn">Cancel</button>
          <button type="submit" class="btn-unsaved-save">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4 20-7z"/></svg>
            Send Request
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- ── UNSAVED CHANGES WARNING MODAL ────────────────────────────────────── -->
  <div id="unsavedChangesModal" class="unsaved-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="unsavedTitle">
    <div class="unsaved-modal-card">
      <div class="unsaved-header">
        <div class="unsaved-icon" aria-hidden="true">⚠️</div>
        <div>
          <h3 id="unsavedTitle"><?= $editing_id !== '' ? 'Unsaved Edits' : 'Unsaved Work' ?></h3>
          <span style="font-size:.85rem;color:var(--mute)"><?= $editing_id !== '' ? 'Editing submission in progress' : 'Submission in progress' ?></span>
        </div>
      </div>
      <div class="unsaved-body">
        <div class="unsaved-alert-callout">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
          <span>Without saving current work, it will not be saved!</span>
        </div>
        <p id="unsavedDesc">
          <?= $editing_id !== ''
            ? 'You are currently editing this submission. If you go to another page without saving, your changes will not be saved. Would you like to save changes or leave without saving?'
            : 'You have unsaved changes in your writing form. If you go to another page without saving, your current work will not be saved. Would you like to save changes or leave without saving?' ?>
        </p>
      </div>
      <div class="unsaved-actions">
        <button type="button" class="btn-unsaved-stay" id="unsavedStayBtn">Stay &amp; Keep Editing</button>
        <button type="button" class="btn-unsaved-leave" id="unsavedLeaveBtn">Without Saving</button>
        <button type="button" class="btn-unsaved-save" id="unsavedSaveBtn">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
          Save Changes
        </button>
      </div>
    </div>
  </div>

  <!-- ── IMAGE FILE SIZE LIMIT MODAL (MAX 2 MB) ────────────────────────── -->
  <div id="imageLimitModal" class="unsaved-modal-backdrop image-limit-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="imgLimitTitle">
    <div class="unsaved-modal-card image-limit-modal-card">
      <div class="unsaved-header">
        <div class="unsaved-icon image-limit-icon-badge" aria-hidden="true">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/>
            <line x1="12" y1="9" x2="12" y2="13"/>
            <line x1="12" y1="17" x2="12.01" y2="17"/>
          </svg>
        </div>
        <div>
          <h3 id="imgLimitTitle">Image Not Suitable</h3>
          <span id="imgLimitSubtitle" style="font-size:.85rem;color:var(--mute)">File size exceeds 2 MB limit</span>
        </div>
      </div>
      <div class="unsaved-body">
        <div class="unsaved-alert-callout">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.2">
            <circle cx="12" cy="12" r="10"/>
            <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
          </svg>
          <span>Selected file is <strong id="imgLimitSizeStrong">0.00 MB</strong> (maximum allowed is 2 MB)!</span>
        </div>
        <p id="imgLimitDesc">
          The image you uploaded is not suitable because its file size exceeds our 2 MB limit. Please compress your image or select another image file that is 2 MB or smaller.
        </p>
      </div>
      <div class="unsaved-actions">
        <button type="button" class="btn-unsaved-stay" id="imgLimitCloseBtn">Close</button>
        <button type="button" class="btn-unsaved-save" id="imgLimitChooseBtn">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
            <polyline points="17 8 12 3 7 8"/>
            <line x1="12" y1="3" x2="12" y2="15"/>
          </svg>
          Choose Another Image
        </button>
      </div>
    </div>
  </div>

  <!-- ── INLINE IMAGE INSERTION MODAL ────────────────────────────────────── -->
  <div id="editorImageModal" class="editor-img-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="imgModalTitle">
    <div class="editor-img-modal-card">
      <div class="eim-header">
        <div class="eim-icon">🖼️</div>
        <div>
          <h3 id="imgModalTitle" style="font:800 1.35rem var(--display);margin:0 0 2px">Insert Image in Article</h3>
          <span style="font-size:.85rem;color:var(--mute)">Add a photo or diagram between your paragraphs</span>
        </div>
        <button type="button" class="sub-modal-close" id="closeImgModalBtn" aria-label="Close dialog" style="margin-left:auto">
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

  <!-- ── TAB 3: Comments ─────────────────────────────────────────────────── -->
  <!-- <div class="mc-panel <?= $active_tab === 'comments' ? 'active' : '' ?>" id="panel-comments" role="tabpanel" aria-labelledby="tab-comments">

    <style>
    .mc-comments-header{margin-bottom:32px}
    .mc-comments-header h2{font:800 2rem var(--display);letter-spacing:-.04em;margin-bottom:6px}
    .mc-comments-header p{color:var(--mute);max-width:54ch}
    .mc-cmt-group{margin-bottom:40px}
    .mc-cmt-group-title{display:flex;align-items:center;gap:12px;margin-bottom:16px;padding-bottom:12px;border-bottom:2px solid var(--ink)}
    .mc-cmt-group-title h3{font:800 1.2rem var(--display);letter-spacing:-.03em;margin:0}
    .mc-cmt-group-title .cmt-badge{display:inline-flex;align-items:center;padding:3px 12px;border-radius:99px;background:#e0efff;border:1.5px solid #3a86ff;font:700 .78rem var(--sans);color:#1a4a8a}
    .mc-cmt-item{display:flex;gap:14px;align-items:flex-start;padding:18px 22px;border:2px solid var(--ink);border-radius:18px;background:#fff;margin-bottom:12px;transition:box-shadow .2s}
    .mc-cmt-item:hover{box-shadow:4px 4px 0 #ffb703}
    .mc-cmt-avatar{flex:none;width:42px;height:42px;border-radius:50%;border:2px solid var(--ink);display:grid;place-items:center;font:800 1rem var(--display);color:#fff}
    .mc-cmt-body{flex:1;min-width:0}
    .mc-cmt-meta{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:4px}
    .mc-cmt-meta strong{font:700 .95rem var(--display)}
    .mc-cmt-meta time{font-size:.8rem;color:var(--mute)}
    .mc-cmt-text{margin:0;font-size:.98rem;line-height:1.6;color:var(--ink)}
    .mc-cmt-empty{text-align:center;padding:70px 30px;border:2px dashed var(--line);border-radius:26px}
    .mc-cmt-empty .es-icon{font-size:2.8rem;margin-bottom:14px}
    .mc-cmt-empty h3{font:800 1.6rem var(--display);letter-spacing:-.04em;margin-bottom:8px}
    .mc-cmt-empty p{color:var(--mute);max-width:38ch;margin:0 auto}
    </style>

    <div class="mc-comments-header">
      <h2>Reader Comments</h2>
      <p>These are the comments readers have left on your published pieces.</p>
    </div>

    <?php if (empty($my_comments)): ?>
      <div class="mc-cmt-empty">
        <div class="es-icon">💬</div>
        <h3>No comments yet</h3>
        <p>Once your work is published and readers leave comments, they will appear here.</p>
      </div>

    <?php else:
      // Group comments by post/article title
      $grouped = [];
      foreach ($my_comments as $cm) {
          $ptitle = $cm['post_title'] ?? ('Article #' . ($cm['post_id'] ?? '?'));
          $grouped[$ptitle][] = $cm;
      }

      $avatar_colors = ['#3a86ff','#9b5de5','#ff5d8f','#06d6a0','#ffb703'];
      $gci = 0;
      foreach ($grouped as $ptitle => $cms):
        $count = count($cms);
    ?>
      <div class="mc-cmt-group">
        <div class="mc-cmt-group-title">
          <h3><?= e($ptitle) ?></h3>
          <span class="cmt-badge"><?= $count ?> comment<?= $count !== 1 ? 's' : '' ?></span>
        </div>
        <?php foreach ($cms as $ci => $cm):
          $av_bg  = $avatar_colors[($gci + $ci) % count($avatar_colors)];
          $av_let = mb_strtoupper(mb_substr($cm['name'] ?? 'A', 0, 1));
          $dt     = isset($cm['time']) ? date('j M Y, g:i a', strtotime($cm['time'])) : '—';
        ?>
          <div class="mc-cmt-item">
            <div class="mc-cmt-avatar" style="background:<?= e($av_bg) ?>"><?= e($av_let) ?></div>
            <div class="mc-cmt-body">
              <div class="mc-cmt-meta">
                <strong><?= e($cm['name'] ?? 'Anonymous') ?></strong>
                <time datetime="<?= e($cm['time'] ?? '') ?>"><?= e($dt) ?></time>
              </div>
              <p class="mc-cmt-text"><?= e($cm['text'] ?? '') ?></p>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php $gci += $count; endforeach; ?>
    <?php endif; ?>

  </div> -->

</main>

<script>
// Expose submission dictionary for view modal
<?php
$subs_dict = [];
foreach (array_merge($my_submissions, $my_drafts) as $ms) {
    if (!empty($ms['id'])) {
        if (function_exists('awis_article_url')) {
            $ms['live_url'] = awis_article_url($ms['title'] ?? '', (string)$ms['id'], $ms['category'] ?? '');
        }
        if (!empty($ms['image'])) {
            $ms['image'] = function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($ms['image']) : $ms['image'];
        } elseif (!empty($ms['image_path'])) {
            $ms['image'] = function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($ms['image_path']) : $ms['image_path'];
        }
        $subs_dict[(string)$ms['id']] = $ms;
    }
}
?>
window.__SUBMISSIONS = <?= json_encode($subs_dict, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
window.__STATUS_CFG  = <?= json_encode($status_cfg, JSON_UNESCAPED_UNICODE) ?>;

(function() {
  // Image preview & dropzone in submit form
  const imgInput = document.getElementById('wk-image');
  const coverDropzone = document.getElementById('coverDropzone');
  const coverDropIcon = document.getElementById('coverDropzoneIcon');
  const coverDropTitle = document.getElementById('coverDropzoneTitle');
  const coverDropSub = document.getElementById('coverDropzoneSub');
  const previewBox = document.getElementById('new-img-preview-box');
  const previewImg = document.getElementById('new-img-preview');
  const previewName = document.getElementById('new-img-name');
  const removeChk = document.getElementById('remove-img-chk');
  const curBox = document.getElementById('current-image-card');

  // ── Image Size Limit Modal (Max 2 MB) ──────────────────────────────────
  const imgLimitModal = document.getElementById('imageLimitModal');
  const imgLimitSizeStrong = document.getElementById('imgLimitSizeStrong');
  const imgLimitSubtitle = document.getElementById('imgLimitSubtitle');
  const imgLimitCloseBtn = document.getElementById('imgLimitCloseBtn');
  const imgLimitChooseBtn = document.getElementById('imgLimitChooseBtn');
  let currentImageTarget = 'cover'; // 'cover' or 'inline'

  function openImageLimitModal(file, target) {
    currentImageTarget = target || 'cover';
    if (imgLimitSizeStrong && file) {
      const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
      imgLimitSizeStrong.textContent = sizeMB + ' MB';
    }
    if (imgLimitSubtitle) {
      imgLimitSubtitle.textContent = (target === 'cover' ? 'Cover image' : 'Content image') + ' exceeds 2 MB limit';
    }
    if (imgLimitModal) {
      imgLimitModal.classList.add('is-open');
      imgLimitModal.setAttribute('aria-hidden', 'false');
      document.body.classList.add('sub-modal-open');
    }
  }

  function closeImageLimitModal() {
    if (imgLimitModal) {
      imgLimitModal.classList.remove('is-open');
      imgLimitModal.setAttribute('aria-hidden', 'true');
      const inlineModal = document.getElementById('editorImageModal');
      if (!inlineModal || !inlineModal.classList.contains('is-open')) {
        document.body.classList.remove('sub-modal-open');
      }
    }
  }

  if (imgLimitCloseBtn) {
    imgLimitCloseBtn.addEventListener('click', closeImageLimitModal);
  }

  if (imgLimitChooseBtn) {
    imgLimitChooseBtn.addEventListener('click', function() {
      const target = currentImageTarget;
      closeImageLimitModal();
      if (target === 'cover') {
        if (imgInput) imgInput.click();
      } else {
        const picker = document.getElementById('inlineImgPicker');
        if (picker) picker.click();
      }
    });
  }

  if (imgLimitModal) {
    imgLimitModal.addEventListener('click', function(e) {
      if (e.target === imgLimitModal) closeImageLimitModal();
    });
  }

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && imgLimitModal && imgLimitModal.classList.contains('is-open')) {
      closeImageLimitModal();
    }
  });

  if (coverDropzone) {
    ['dragenter', 'dragover'].forEach(name => {
      coverDropzone.addEventListener(name, () => coverDropzone.classList.add('is-dragover'));
    });
    ['dragleave', 'drop'].forEach(name => {
      coverDropzone.addEventListener(name, () => coverDropzone.classList.remove('is-dragover'));
    });
  }

  if (imgInput && previewBox && previewImg) {
    imgInput.addEventListener('change', function() {
      const file = this.files && this.files[0];
      const maxBytes = 2 * 1024 * 1024; // 2 MB limit
      const fbCoverImg = document.getElementById('feedback-wk-image');

      if (file) {
        // Enforce max 2 MB immediately on client-side
        if (file.size > maxBytes) {
          const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
          
          // CHANGE THE DROP BOX TO ERROR STATE (NO NATIVE POPUP ALERT)
          if (coverDropzone) {
            coverDropzone.classList.remove('is-success');
            coverDropzone.classList.add('is-error');
          }
          if (coverDropIcon) {
            coverDropIcon.innerHTML = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>';
          }
          if (coverDropTitle) {
            coverDropTitle.textContent = 'Not suitable (' + sizeMB + ' MB)';
          }
          if (coverDropSub) {
            coverDropSub.innerHTML = '<strong>Not suitable — image exceeds 2 MB.</strong> Click or drag a smaller image here.';
          }

          if (fbCoverImg) {
            fbCoverImg.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Image is not suitable (' + sizeMB + ' MB). Must be 2 MB or less.';
            fbCoverImg.classList.add('is-visible');
          }
          imgInput.classList.add('is-invalid');
          imgInput.value = ''; // clear input so oversized file cannot be uploaded
          previewBox.style.display = 'none';
          if (curBox && (!removeChk || !removeChk.checked)) curBox.style.opacity = '1';
          openImageLimitModal(file, 'cover');
          return;
        }

        // VALID FILE (<= 2 MB)
        if (coverDropzone) {
          coverDropzone.classList.remove('is-error');
          coverDropzone.classList.add('is-success');
        }
        if (coverDropIcon) {
          coverDropIcon.innerHTML = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>';
        }
        const sizeStr = file.size > 1024 * 1024
          ? (file.size / (1024 * 1024)).toFixed(2) + ' MB'
          : Math.round(file.size / 1024) + ' KB';
        if (coverDropTitle) {
          coverDropTitle.textContent = file.name + ' (' + sizeStr + ')';
        }
        if (coverDropSub) {
          coverDropSub.textContent = '✓ Ready to upload. Click or drag another image anytime to change.';
        }

        if (fbCoverImg) {
          fbCoverImg.textContent = '';
          fbCoverImg.classList.remove('is-visible');
        }
        imgInput.classList.remove('is-invalid');

        const reader = new FileReader();
        reader.onload = function(e) {
          previewImg.src = e.target.result;
          previewBox.style.display = 'flex';
          if (previewName) previewName.textContent = file.name + ' (' + sizeStr + ')';
          if (curBox) curBox.style.opacity = '0.35';
          if (removeChk) removeChk.checked = false;
        };
        reader.readAsDataURL(file);
      } else {
        if (coverDropzone) {
          coverDropzone.classList.remove('is-error', 'is-success');
        }
        if (coverDropIcon) {
          coverDropIcon.innerHTML = '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>';
        }
        if (coverDropTitle) {
          coverDropTitle.textContent = 'Choose a cover image or drag & drop here';
        }
        if (coverDropSub) {
          coverDropSub.textContent = 'JPG, PNG, GIF, WebP · Max 2 MB';
        }
        previewBox.style.display = 'none';
        if (curBox && (!removeChk || !removeChk.checked)) curBox.style.opacity = '1';
      }
    });
  }

  if (removeChk && curBox) {
    removeChk.addEventListener('change', function() {
      curBox.style.opacity = this.checked ? '0.35' : '1';
      if (this.checked && imgInput) {
        imgInput.value = '';
        if (previewBox) previewBox.style.display = 'none';
      }
    });
  }

  // ── SUBMISSION VIEW MODAL LOGIC ──────────────────────────────────────────
  const modal = document.getElementById('subViewModal');
  const modalTitle = document.getElementById('modalSubTitle');
  const modalCat = document.getElementById('modalSubCat');
  const modalWords = document.getElementById('modalSubWords');
  const modalTime = document.getElementById('modalSubTime');
  const modalStatus = document.getElementById('modalSubStatus');
  const modalDateText = document.getElementById('modalSubDateText');
  const modalContent = document.getElementById('modalSubContent');
  const modalImgWrap = document.getElementById('modalImgWrap');
  const modalSubImg = document.getElementById('modalSubImg');
  const modalFbBox = document.getElementById('modalFeedbackBox');
  const modalFbText = document.getElementById('modalFeedbackText');
  const modalStatusNote = document.getElementById('modalStatusNote');
  const modalStatusNoteText = document.getElementById('modalStatusNoteText');
  const modalHistory = document.getElementById('modalSubHistory');
  const modalEditBtn = document.getElementById('modalEditBtn');
  const modalEditBtnText = document.getElementById('modalEditBtnText');
  const modalLiveBtn = document.getElementById('modalLiveBtn');
  const closeBtn = document.getElementById('closeSubModalBtn');
  const dismissBtn = document.getElementById('modalDismissBtn');
  const copyBtn = document.getElementById('copySubContentBtn');
  const copyBtnText = document.getElementById('copyBtnText');

  let activeSubContent = '';

  function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
  }

  window.openSubModal = function(subId) {
    if (!modal) return;
    const sub = window.__SUBMISSIONS && window.__SUBMISSIONS[subId];
    if (!sub) return;

    activeSubContent = sub.content || '';

    // Title
    if (modalTitle) modalTitle.textContent = sub.title || 'Untitled';

    // Category
    if (modalCat) modalCat.textContent = sub.category || 'Piece';

    // Word count & Read time (excluding HTML tags)
    const cleanWordText = activeSubContent.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
    const words = cleanWordText ? cleanWordText.split(/\s+/).length : 0;
    const mins = Math.max(1, Math.ceil(words / 200));
    if (modalWords) modalWords.textContent = words + ' words';
    if (modalTime) modalTime.textContent = '~' + mins + ' min read';

    // Status pill
    const st = sub.status || 'Pending Review';
    const displaySt = (st === 'Returned by Admin') ? 'Under Review' : st;
    const cfg = (window.__STATUS_CFG && window.__STATUS_CFG[st]) || { bg: '#fff4cc', color: '#9a6b00', icon: '⏳' };
    if (modalStatus) {
      modalStatus.textContent = (cfg.icon ? cfg.icon + ' ' : '') + displaySt;
      modalStatus.style.background = cfg.bg || '#fff4cc';
      modalStatus.style.color = cfg.color || '#9a6b00';
    }

    // Submission Date
    if (modalDateText) {
      let dtStr = '—';
      if (sub.time) {
        const d = new Date(sub.time);
        dtStr = isNaN(d) ? sub.time : d.toLocaleString('en-US', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
      }
      modalDateText.textContent = (st === 'Draft' ? 'Saved on ' : 'Submitted on ') + dtStr;
    }

    // Image
    if (modalImgWrap && modalSubImg) {
      if (sub.image) {
        modalSubImg.src = sub.image;
        modalImgWrap.style.display = 'block';
      } else {
        modalSubImg.src = '';
        modalImgWrap.style.display = 'none';
      }
    }

    // Feedback
    if (modalFbBox && modalFbText) {
      if (st !== 'Returned by Admin' && sub.feedback && sub.feedback.trim() !== '') {
        modalFbText.textContent = '“' + sub.feedback + '”';
        modalFbBox.style.display = 'block';
      } else {
        modalFbBox.style.display = 'none';
      }
    }

    // Status Note helper
    if (modalStatusNote && modalStatusNoteText) {
      if (st === 'Draft') {
        modalStatusNoteText.textContent = 'This is a private draft. It has not been submitted for review yet and is only visible to you.';
        modalStatusNote.style.display = 'flex';
        modalStatusNote.style.background = '#f0f0f5';
        modalStatusNote.style.color = '#555567';
      } else if (st === 'Needs Revision') {
        modalStatusNoteText.textContent = 'Your coordinator returned this piece for revisions. See feedback above and click Edit below to resubmit.';
        modalStatusNote.style.display = 'flex';
        modalStatusNote.style.background = '#ffe1e6';
        modalStatusNote.style.color = '#c0392b';
      } else if (st === 'Pending Admin Approval') {
        modalStatusNoteText.textContent = 'Approved by your coordinator! It is currently awaiting central admin approval for publication.';
        modalStatusNote.style.display = 'flex';
        modalStatusNote.style.background = '#e0efff';
        modalStatusNote.style.color = '#1a4a8a';
      } else if (st === 'Published') {
        modalStatusNoteText.textContent = 'This piece is published live on the AWIS Blog! Readers can now view and comment on your writing.';
        modalStatusNote.style.display = 'flex';
        modalStatusNote.style.background = '#d9f7e8';
        modalStatusNote.style.color = '#0a7040';
      } else if (st === 'Returned by Admin') {
        modalStatusNoteText.textContent = 'This submission is undergoing review by your coordinator.';
        modalStatusNote.style.display = 'flex';
        modalStatusNote.style.background = '#fff4cc';
        modalStatusNote.style.color = '#9a6b00';
      } else {
        modalStatusNoteText.textContent = 'This submission is waiting for review by your coordinator.';
        modalStatusNote.style.display = 'flex';
        modalStatusNote.style.background = '#fff4cc';
        modalStatusNote.style.color = '#9a6b00';
      }
    }

    // Content Reader
    if (modalContent) {
      if (activeSubContent.indexOf('<') !== -1) {
        modalContent.innerHTML = activeSubContent;
        modalContent.classList.add('is-rich');
      } else {
        const paras = escapeHtml(activeSubContent).split(/\n\s*\n/);
        modalContent.innerHTML = paras.map(p => '<p>' + p.replace(/\n/g, '<br>') + '</p>').join('');
        modalContent.classList.remove('is-rich');
      }
      if (sub.category && (sub.category.toLowerCase().includes('poem') || sub.category.toLowerCase().includes('poet'))) {
        modalContent.classList.add('is-poem');
      } else {
        modalContent.classList.remove('is-poem');
      }
    }

    // History Log
    if (modalHistory) {
      const history = sub.history || [];
      if (history.length === 0) {
        modalHistory.innerHTML = '<div style="color:var(--mute);font-size:.88rem">No timeline events recorded yet.</div>';
      } else {
        let hHtml = '';
        const list = [...history].reverse();
        list.forEach(h => {
          let cls = 'ht-entry';
          const act = (h.action || '').toLowerCase();
          if (act.includes('resubmit')) cls += ' ht-resubmit';
          if (act.includes('return')) cls += ' ht-return';

          let hAction = h.action || 'Event';
          let hNote = h.note || '';
          if (st === 'Returned by Admin' && act.includes('admin')) {
            hAction = 'In coordinator review';
            hNote = '';
          }

          let hDate = '—';
          if (h.at) {
            const rawAt = String(h.at).trim();
            const d = new Date(rawAt.includes('T') ? rawAt : rawAt.replace(/-/g, '/'));
            hDate = isNaN(d) ? h.at : d.toLocaleString('en-US', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
          }
          hHtml += `<div class="${cls}">
            <span class="ht-action">${escapeHtml(hAction)}</span>
            ${hNote ? `<div class="ht-note">“${escapeHtml(hNote)}”</div>` : ''}
            <span class="ht-meta">By ${escapeHtml(h.by || 'system')} on ${escapeHtml(hDate)}</span>
          </div>`;
        });
        modalHistory.innerHTML = hHtml;
      }
    }

    // Edit button in modal
    if (modalEditBtn && modalEditBtnText) {
      modalEditBtn.href = 'mycorner?tab=submit&edit=' + encodeURIComponent(sub.id);
      if (st === 'Draft') {
        modalEditBtnText.textContent = 'Edit & Submit Draft';
        modalEditBtn.className = 'btn';
      } else if (st === 'Needs Revision') {
        modalEditBtnText.textContent = 'Edit & Resubmit';
        modalEditBtn.className = 'btn btn-urgent';
      } else if (st === 'Published') {
        modalEditBtnText.textContent = 'Edit Piece';
        modalEditBtn.className = 'btn line';
      } else {
        modalEditBtnText.textContent = 'Edit Submission';
        modalEditBtn.className = 'btn';
      }
    }

    // Live link if published
    if (modalLiveBtn) {
      if (st === 'Published') {
        modalLiveBtn.href = sub.live_url || ('article/' + encodeURIComponent(sub.id));
        modalLiveBtn.style.display = 'inline-flex';
      } else {
        modalLiveBtn.style.display = 'none';
      }
    }

    // Open modal
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('sub-modal-open');

    // Update URL without reload
    if (window.history && window.history.pushState) {
      const url = new URL(window.location);
      url.searchParams.set('tab', st === 'Draft' ? 'drafts' : 'submissions');
      url.searchParams.set('view', sub.id);
      window.history.pushState({ subId: sub.id }, '', url);
    }
  };

  window.closeSubModal = function() {
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('sub-modal-open');

    if (window.history && window.history.pushState) {
      const url = new URL(window.location);
      const curTab = url.searchParams.get('tab') || 'submissions';
      url.searchParams.set('tab', curTab);
      url.searchParams.delete('view');
      window.history.pushState({}, '', url);
    }
  };

  if (closeBtn) closeBtn.addEventListener('click', closeSubModal);
  if (dismissBtn) dismissBtn.addEventListener('click', closeSubModal);

  // Close on backdrop click
  if (modal) {
    modal.addEventListener('click', function(e) {
      if (e.target === modal) closeSubModal();
    });
  }

  // Close on Escape key
  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) {
      closeSubModal();
    }
  });

  // Copy text button
  if (copyBtn && copyBtnText) {
    copyBtn.addEventListener('click', function() {
      if (!activeSubContent) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(activeSubContent).then(() => {
          copyBtnText.textContent = 'Copied!';
          setTimeout(() => { copyBtnText.textContent = 'Copy Text'; }, 2000);
        }).catch(() => {
          // Fallback
          fallbackCopyText(activeSubContent);
        });
      } else {
        fallbackCopyText(activeSubContent);
      }
    });
  }

  function fallbackCopyText(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    try {
      document.execCommand('copy');
      if (copyBtnText) {
        copyBtnText.textContent = 'Copied!';
        setTimeout(() => { copyBtnText.textContent = 'Copy Text'; }, 2000);
      }
    } catch (err) {}
    document.body.removeChild(ta);
  }

  // Handle click on View Work / Preview Draft buttons on cards
  document.addEventListener('click', function(e) {
    const btn = e.target.closest('.btn-view-sub');
    if (!btn) return;
    e.preventDefault();
    const id = btn.getAttribute('data-sub-id');
    if (id) openSubModal(id);
  });

  // Auto-open modal if view param in URL
  const initialView = <?= json_encode($view_id, JSON_UNESCAPED_UNICODE) ?>;
  if (initialView && window.__SUBMISSIONS && window.__SUBMISSIONS[initialView]) {
    openSubModal(initialView);
  }

  // Support browser Back/Forward navigation
  window.addEventListener('popstate', function(e) {
    const params = new URLSearchParams(window.location.search);
    const view = params.get('view');
    if (view && window.__SUBMISSIONS && window.__SUBMISSIONS[view]) {
      openSubModal(view);
    } else if (modal && modal.classList.contains('is-open')) {
      modal.classList.remove('is-open');
      modal.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('sub-modal-open');
    }
  });

  // ── INLINE FIELD VALIDATION & REAL-TIME FEEDBACK ─────────────────────────
  const inputTitle = document.getElementById('wk-title');
  const selectCat = document.getElementById('wk-category');
  const textContent = document.getElementById('wk-content');
  const editorEl = document.getElementById('wk-editor');
  const toolbar = document.getElementById('editorToolbar');
  const fbTitle = document.getElementById('feedback-wk-title');
  const fbCat = document.getElementById('feedback-wk-category');
  const fbContent = document.getElementById('feedback-wk-content');
  const charCountEl = document.getElementById('charCount');
  const wordCountEl = document.getElementById('wordCount');
  const imgCountEl = document.getElementById('imgCount');
  const contentCounter = document.getElementById('contentCounter');
  const editorContainer = document.getElementById('awisEditorContainer');
  const workForm = document.querySelector('form[action*="submit_work"]') || document.querySelector('.mc-form-main form');
  const saveDraftBtn = document.getElementById('saveDraftBtn');
  const submitWorkBtn = document.getElementById('submitWorkBtn');
  const submitActionInput = document.getElementById('submitActionInput');

  // Rich Text Image Insertion Modal elements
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

  // Initialize editor content from hidden textarea or pre-rendered editor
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

    // Attach inline delete button to any loaded figures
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
  }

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

  // Configure default block element to <p>
  try {
    document.execCommand('defaultParagraphSeparator', false, 'p');
  } catch (err) {}

  // Format toolbar command execution with selection preservation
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

      // If user clicks Quote button while already inside a blockquote: toggle it off to <p>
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

      // If user clicks P button while inside a blockquote: convert/unwrap to <p>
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

      // Robust DOM fallback: convert current block element directly to <p>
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

  function placeCaretAtStart(el) {
    if (!el) return;
    el.focus();
    try {
      const range = document.createRange();
      const sel = window.getSelection();
      range.selectNodeContents(el);
      range.collapse(true);
      sel.removeAllRanges();
      sel.addRange(range);
    } catch (err) {}
  }

  function isNodeVisuallyEmpty(node) {
    if (!node) return true;
    if (node.nodeType === 3) {
      return (node.textContent || '').replace(/[\u200B-\u200D\uFEFF\s\u00A0]/g, '').length === 0;
    }
    if (node.nodeType === 1) {
      if (node.querySelector && node.querySelector('img, figure, table')) return false;
      const txt = (node.textContent || '').replace(/[\u200B-\u200D\uFEFF\s\u00A0]/g, '');
      return txt.length === 0;
    }
    return true;
  }

  function isCaretAtEndOfNode(container, sel) {
    if (!container || !sel || !sel.rangeCount) return false;
    try {
      const range = sel.getRangeAt(0);
      const testRange = document.createRange();
      testRange.selectNodeContents(container);
      testRange.setStart(range.endContainer, range.endOffset);
      const textAfter = (testRange.toString() || '').replace(/[\u200B-\u200D\uFEFF\s\u00A0]/g, '');
      if (textAfter.length > 0) return false;
      const clone = testRange.cloneContents();
      return clone.querySelectorAll('img, figure, table').length === 0;
    } catch (e) {
      return false;
    }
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

  // Prevent toolbar buttons from stealing focus / clearing selection from editor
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

  // Delete inline image button inside editor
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
        return;
      }

      // Clicking below the lowest element in editor canvas creates/focuses next paragraph
      const last = editorEl.lastElementChild;
      if (last) {
        const lastRect = last.getBoundingClientRect();
        if (e.clientY > lastRect.bottom) {
          let targetP = null;
          if (last.nodeName === 'P' && isNodeVisuallyEmpty(last)) {
            targetP = last;
          } else {
            targetP = document.createElement('p');
            targetP.innerHTML = '<br>';
            editorEl.appendChild(targetP);
          }
          placeCaretAtStart(targetP);
          syncEditorToTextarea();
          updateToolbarActiveState();
        }
      }
    });

    editorEl.addEventListener('keydown', function(e) {
      const sel = window.getSelection();
      if (!sel || !sel.rangeCount) return;

      // Find if caret is inside a blockquote
      let bq = null;
      let curr = sel.anchorNode;
      while (curr && curr !== editorEl) {
        if (curr.nodeName === 'BLOCKQUOTE') {
          bq = curr;
          break;
        }
        curr = curr.parentNode;
      }

      // 1. Ctrl+Enter or Cmd+Enter: Instant breakout from quote or block
      if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        const targetBlock = bq || (function() {
          let b = sel.anchorNode;
          while (b && b.parentNode !== editorEl && b !== editorEl) b = b.parentNode;
          return b;
        })();
        const newP = document.createElement('p');
        newP.innerHTML = '<br>';
        if (targetBlock && targetBlock !== editorEl) {
          targetBlock.insertAdjacentElement('afterend', newP);
        } else {
          editorEl.appendChild(newP);
        }
        placeCaretAtStart(newP);
        syncEditorToTextarea();
        updateToolbarActiveState();
        return;
      }

      // 2. Down Arrow at the end of a quote: move to / create next paragraph
      if (e.key === 'ArrowDown' && !e.shiftKey && !e.altKey) {
        if (bq && isCaretAtEndOfNode(bq, sel)) {
          if (!bq.nextElementSibling) {
            e.preventDefault();
            const newP = document.createElement('p');
            newP.innerHTML = '<br>';
            bq.insertAdjacentElement('afterend', newP);
            placeCaretAtStart(newP);
            syncEditorToTextarea();
            updateToolbarActiveState();
            return;
          }
        }
      }

      // 3. Enter key handling
      if (e.key === 'Enter' && !e.shiftKey) {
        if (bq) {
          // Find current block / line inside bq
          let block = sel.anchorNode;
          while (block && block.parentNode !== bq && block !== bq) {
            block = block.parentNode;
          }

          // Check if inside a list item inside bq
          let li = null;
          let n = sel.anchorNode;
          while (n && n !== bq && n !== editorEl) {
            if (n.nodeName === 'LI') { li = n; break; }
            n = n.parentNode;
          }

          // Case A: Inside a list in bq on an empty bullet -> breakout of both list and quote!
          if (li && isNodeVisuallyEmpty(li)) {
            e.preventDefault();
            const parentList = li.parentNode;
            li.remove();
            if (parentList && parentList.children.length === 0) {
              parentList.remove();
            }
            const newP = document.createElement('p');
            newP.innerHTML = '<br>';
            bq.insertAdjacentElement('afterend', newP);
            placeCaretAtStart(newP);
            syncEditorToTextarea();
            updateToolbarActiveState();
            return;
          }

          // Case B: Current block in bq is empty -> breakout to next paragraph!
          if (block && block !== bq && isNodeVisuallyEmpty(block)) {
            e.preventDefault();
            block.remove();
            const newP = document.createElement('p');
            newP.innerHTML = '<br>';
            bq.insertAdjacentElement('afterend', newP);
            placeCaretAtStart(newP);
            syncEditorToTextarea();
            updateToolbarActiveState();
            return;
          }

          // Case C: Entire bq is empty -> convert back to paragraph
          if (isNodeVisuallyEmpty(bq)) {
            e.preventDefault();
            const newP = document.createElement('p');
            newP.innerHTML = '<br>';
            bq.parentNode.replaceChild(newP, bq);
            placeCaretAtStart(newP);
            syncEditorToTextarea();
            updateToolbarActiveState();
            return;
          }

          // Case D: If not in a list and at the end of the quote text -> start next line!
          if (!li && isCaretAtEndOfNode(bq, sel)) {
            e.preventDefault();
            while (bq.lastChild && (bq.lastChild.nodeName === 'BR' || (bq.lastChild.nodeType === 3 && !bq.lastChild.textContent.trim()))) {
              bq.removeChild(bq.lastChild);
            }
            const newP = document.createElement('p');
            newP.innerHTML = '<br>';
            bq.insertAdjacentElement('afterend', newP);
            placeCaretAtStart(newP);
            syncEditorToTextarea();
            updateToolbarActiveState();
            return;
          }
        }

        // Inside lists or headings, keep default Enter behavior; otherwise move to next line (<br>)
        let inListOrHeading = false;
        let checkNode = sel.anchorNode;
        while (checkNode && checkNode !== editorEl) {
          if (/^(LI|UL|OL|H1|H2|H3|H4|H5|H6)$/i.test(checkNode.nodeName)) {
            inListOrHeading = true;
            break;
          }
          checkNode = checkNode.parentNode;
        }

        if (!inListOrHeading) {
          e.preventDefault();
          let inserted = false;
          try {
            inserted = document.execCommand('insertLineBreak', false, null);
          } catch (err) { inserted = false; }
          if (!inserted && sel && sel.rangeCount) {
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
          return;
        }

        // Set default paragraph separator
        try {
          document.execCommand('defaultParagraphSeparator', false, 'p');
        } catch (err) {}
      }
    });

    editorEl.addEventListener('input', function() {
      syncEditorToTextarea();
      validateContent(false);
      updateToolbarActiveState();
    });

    editorEl.addEventListener('paste', function() {
      setTimeout(function() {
        syncEditorToTextarea();
        validateContent(false);
        updateToolbarActiveState();
      }, 0);
    });

    editorEl.addEventListener('blur', function() {
      syncEditorToTextarea();
      validateContent(true);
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

  if (editorContainer && editorEl) {
    editorContainer.addEventListener('click', function(e) {
      if (!e.target.closest('.editor-toolbar') && e.target !== editorEl && !editorEl.contains(e.target)) {
        const last = editorEl.lastElementChild;
        if (last && (last.nodeName === 'BLOCKQUOTE' || last.nodeName === 'UL' || last.nodeName === 'OL' || last.nodeName === 'FIGURE' || last.nodeName === 'HR' || /^H[1-6]$/i.test(last.nodeName))) {
          const newP = document.createElement('p');
          newP.innerHTML = '<br>';
          editorEl.appendChild(newP);
          placeCaretAtStart(newP);
          syncEditorToTextarea();
          updateToolbarActiveState();
        } else {
          editorEl.focus();
        }
      }
    });
  }

  function resetEimDropzone() {
    const dropzone = document.getElementById('eimDropzone');
    if (dropzone) dropzone.classList.remove('is-error', 'is-success', 'is-dragover');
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

  // Image insertion modal open/close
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

  // Close image modal on backdrop click
  if (inlineImgModal) {
    inlineImgModal.addEventListener('click', function(e) {
      if (e.target === inlineImgModal) closeImageModal();
    });
  }

  // Tab switching inside Image Modal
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

  // File upload logic
  function uploadImageFile(file) {
    if (!file) return;
    const dropzone = document.getElementById('eimDropzone');
    const eimDropIcon = document.getElementById('eimDropIcon');
    const eimDropTitle = document.getElementById('eimDropTitle');
    const eimDropSub = document.getElementById('eimDropSub');

    if (!file.type.match(/^image\/(jpeg|png|gif|webp)$/)) {
      if (dropzone) {
        dropzone.classList.remove('is-success');
        dropzone.classList.add('is-error');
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
      if (dropzone) {
        dropzone.classList.remove('is-success');
        dropzone.classList.add('is-error');
      }
      if (eimDropIcon) {
        eimDropIcon.innerHTML = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>';
      }
      if (eimDropTitle) {
        eimDropTitle.textContent = 'Not suitable (' + sizeMB + ' MB)';
      }
      if (eimDropSub) {
        eimDropSub.innerHTML = '<strong>Not suitable — image exceeds 2 MB.</strong> Click Browse or drag a smaller image here.';
      }
      if (eimUploadStatus) {
        eimUploadStatus.style.display = 'block';
        eimUploadStatus.style.color = '#dc2626';
        eimUploadStatus.textContent = '⚠️ Not suitable: Image size is ' + sizeMB + ' MB (maximum allowed is 2 MB).';
      }
      if (eimUploadPreviewWrap) eimUploadPreviewWrap.style.display = 'none';
      if (inlineImgPicker) inlineImgPicker.value = '';
      openImageLimitModal(file, 'inline');
      return;
    }

    if (dropzone) {
      dropzone.classList.remove('is-error');
      dropzone.classList.add('is-success');
    }
    if (eimDropIcon) {
      eimDropIcon.innerHTML = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>';
    }
    const sizeStr = file.size > 1024 * 1024
      ? (file.size / (1024 * 1024)).toFixed(2) + ' MB'
      : Math.round(file.size / 1024) + ' KB';
    if (eimDropTitle) {
      eimDropTitle.textContent = file.name + ' (' + sizeStr + ')';
    }
    if (eimDropSub) {
      eimDropSub.textContent = '✓ Ready to insert. Click Browse or drag another image to change.';
    }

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

    fetch('mycorner', {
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
        const file = e.dataTransfer.files[0];
        uploadImageFile(file);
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

  // Confirm image insert button
  if (confirmInsertImgBtn) {
    confirmInsertImgBtn.addEventListener('click', function() {
      const isUrlTab = eimTabUrl && eimTabUrl.classList.contains('active');
      let finalImgUrl = '';
      if (isUrlTab) {
        finalImgUrl = eimUrlInput ? eimUrlInput.value.trim() : '';
      } else {
        finalImgUrl = activeUploadedUrl;
      }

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

  // Drag and drop onto editor area
  if (editorEl && editorContainer) {
    ['dragenter', 'dragover'].forEach(eventName => {
      editorEl.addEventListener(eventName, function(e) {
        e.preventDefault();
        e.stopPropagation();
        editorContainer.classList.add('is-dragover');
      }, false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
      editorEl.addEventListener(eventName, function(e) {
        e.preventDefault();
        e.stopPropagation();
        editorContainer.classList.remove('is-dragover');
      }, false);
    });

    editorEl.addEventListener('drop', function(e) {
      if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
        const file = e.dataTransfer.files[0];
        if (file.type && file.type.match(/^image\//)) {
          uploadImageFile(file);
          openImageModal();
        }
      }
    });
  }

  function validateTitle(showMsg) {
    if (!inputTitle) return true;
    const val = inputTitle.value.trim();
    if (val.length === 0) {
      if (showMsg && fbTitle) {
        fbTitle.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Please enter a title for your work.';
        fbTitle.classList.add('is-visible');
        inputTitle.classList.add('is-invalid');
        inputTitle.classList.remove('is-valid');
      }
      return false;
    } else if (val.length < 2) {
      if (showMsg && fbTitle) {
        fbTitle.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Title must be at least 2 characters.';
        fbTitle.classList.add('is-visible');
        inputTitle.classList.add('is-invalid');
        inputTitle.classList.remove('is-valid');
      }
      return false;
    } else {
      if (fbTitle) {
        fbTitle.textContent = '';
        fbTitle.classList.remove('is-visible');
      }
      inputTitle.classList.remove('is-invalid');
      inputTitle.classList.add('is-valid');
      return true;
    }
  }

  function validateCategory(showMsg) {
    if (!selectCat) return true;
    const val = selectCat.value.trim();
    if (val === '') {
      if (showMsg && fbCat) {
        fbCat.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Please choose a category for your piece.';
        fbCat.classList.add('is-visible');
        selectCat.classList.add('is-invalid');
        selectCat.classList.remove('is-valid');
      }
      return false;
    } else {
      if (fbCat) {
        fbCat.textContent = '';
        fbCat.classList.remove('is-visible');
      }
      selectCat.classList.remove('is-invalid');
      selectCat.classList.add('is-valid');
      return true;
    }
  }

  function hasEditorContent() {
    if (editorEl) {
      if (editorEl.querySelectorAll('img').length > 0) return true;
      const clean = (editorEl.innerText || editorEl.textContent || '').replace(/[\u00a0\s]+/g, ' ').trim();
      return clean.length > 0;
    }
    if (textContent) {
      const clean = textContent.value.replace(/<[^>]*>/g, '').replace(/&nbsp;/gi, ' ').replace(/[\u00a0\s]+/g, ' ').trim();
      return clean.length > 0 || /<img/i.test(textContent.value);
    }
    return false;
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
        contentCounter.classList.add('is-valid');
        contentCounter.classList.remove('is-invalid');
      } else {
        contentCounter.classList.remove('is-valid');
        if (chars > 0 || imgs > 0) contentCounter.classList.add('is-invalid');
      }
    }

    if (saveDraftBtn) {
      const hasContent = hasEditorContent();
      if (hasContent) {
        saveDraftBtn.classList.remove('btn-draft-disabled');
        saveDraftBtn.removeAttribute('aria-disabled');
      } else {
        saveDraftBtn.classList.add('btn-draft-disabled');
        saveDraftBtn.setAttribute('aria-disabled', 'true');
      }
    }
  }

  function validateContent(showMsg) {
    syncEditorToTextarea();
    if (!editorEl) return true;
    const text = (editorEl.innerText || editorEl.textContent || '').trim();
    const chars = text.length;
    const imgs = editorEl.querySelectorAll('img').length;
    updateContentCounter();

    if (chars === 0 && imgs === 0) {
      if (showMsg && fbContent) {
        fbContent.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Please write your piece before submitting.';
        fbContent.classList.add('is-visible');
        if (editorContainer) {
          editorContainer.classList.add('is-invalid');
          editorContainer.classList.remove('is-valid');
        }
      }
      return false;
    } else if (chars < 30 && imgs === 0) {
      if (showMsg && fbContent) {
        fbContent.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Content is too short — minimum 30 characters required (currently ' + chars + ').';
        fbContent.classList.add('is-visible');
        if (editorContainer) {
          editorContainer.classList.add('is-invalid');
          editorContainer.classList.remove('is-valid');
        }
      }
      return false;
    } else {
      if (fbContent) {
        fbContent.textContent = '';
        fbContent.classList.remove('is-visible');
      }
      if (editorContainer) {
        editorContainer.classList.remove('is-invalid');
        editorContainer.classList.add('is-valid');
      }
      return true;
    }
  }

  const inputCoverImg = document.getElementById('wk-image');
  const chkRemoveImg = document.getElementById('remove-img-chk');
  const fbCoverImg = document.getElementById('feedback-wk-image');
  const hasServerExistingImg = <?= !empty($existing_image) ? 'true' : 'false' ?>;

  function validateCoverImage(showMsg) {
    const hasNewFile = inputCoverImg && inputCoverImg.files && inputCoverImg.files.length > 0;
    const isRemoveChecked = chkRemoveImg && chkRemoveImg.checked;
    const isImagePresent = hasNewFile || (hasServerExistingImg && !isRemoveChecked);
    const maxBytes = 2 * 1024 * 1024; // 2 MB

    if (hasNewFile) {
      const file = inputCoverImg.files[0];
      if (file && file.size > maxBytes) {
        if (coverDropzone) {
          coverDropzone.classList.remove('is-success');
          coverDropzone.classList.add('is-error');
        }
        if (showMsg && fbCoverImg) {
          const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
          fbCoverImg.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Image is not suitable (' + sizeMB + ' MB). Cover image must be 2 MB or less.';
          fbCoverImg.classList.add('is-visible');
        }
        if (inputCoverImg) inputCoverImg.classList.add('is-invalid');
        if (showMsg) openImageLimitModal(file, 'cover');
        return false;
      }
    }

    if (isImagePresent) {
      if (fbCoverImg) {
        fbCoverImg.textContent = '';
        fbCoverImg.classList.remove('is-visible');
      }
      if (inputCoverImg) inputCoverImg.classList.remove('is-invalid');
      return true;
    }

    if (showMsg && fbCoverImg) {
      fbCoverImg.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Cover image is mandatory. Please select a cover image for your piece.';
      fbCoverImg.classList.add('is-visible');
    }
    if (inputCoverImg) inputCoverImg.classList.add('is-invalid');
    return false;
  }

  if (inputCoverImg) {
    inputCoverImg.addEventListener('change', () => validateCoverImage(false));
  }
  if (chkRemoveImg) {
    chkRemoveImg.addEventListener('change', () => validateCoverImage(true));
  }

  if (inputTitle) {
    inputTitle.addEventListener('input', () => validateTitle(false));
    inputTitle.addEventListener('blur', () => validateTitle(true));
  }
  if (selectCat) {
    selectCat.addEventListener('change', () => validateCategory(true));
    selectCat.addEventListener('blur', () => validateCategory(true));
  }
  updateContentCounter();

  // ── UNSAVED CHANGES TRACKING & WARNING MODAL ─────────────────────────────
  let isSubmitting = false;
  const isEditing = <?= ($editing_id !== '') ? 'true' : 'false' ?>;
  const initialTitle = inputTitle ? inputTitle.value : '';
  const initialCat = selectCat ? selectCat.value : '';
  const initialContent = textContent ? textContent.value : '';
  const unsavedModal = document.getElementById('unsavedChangesModal');
  const unsavedStayBtn = document.getElementById('unsavedStayBtn');
  const unsavedLeaveBtn = document.getElementById('unsavedLeaveBtn');
  const unsavedSaveBtn = document.getElementById('unsavedSaveBtn');
  let pendingNavUrl = null;

  function isFormDirty() {
    if (isSubmitting) return false;
    const submitPanel = document.getElementById('panel-submit');
    if (!submitPanel || !submitPanel.classList.contains('active')) return false;
    syncEditorToTextarea();
    if (!inputTitle || !selectCat || !textContent) return false;
    const currentTitle = inputTitle.value;
    const currentCat = selectCat.value;
    const currentContent = textContent.value;
    const hasNewImage = inputCoverImg && inputCoverImg.files && inputCoverImg.files.length > 0;
    const isImageRemoved = chkRemoveImg && chkRemoveImg.checked;

    return (currentTitle !== initialTitle ||
            currentCat !== initialCat ||
            currentContent !== initialContent ||
            hasNewImage ||
            isImageRemoved);
  }

  if (saveDraftBtn) {
    saveDraftBtn.addEventListener('click', function(e) {
      syncEditorToTextarea();
      if (submitActionInput) submitActionInput.value = 'save_draft';

      if (!hasEditorContent()) {
        e.preventDefault();
        e.stopPropagation();
        if (fbContent) {
          fbContent.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Please add some content before saving as a draft.';
          fbContent.classList.add('is-visible');
        }
        if (editorContainer) {
          editorContainer.classList.add('is-invalid');
          editorContainer.classList.remove('is-valid');
        }
        if (editorEl) {
          editorEl.focus();
          editorEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        return false;
      }
    });
  }

  if (submitWorkBtn) {
    submitWorkBtn.addEventListener('click', function() {
      syncEditorToTextarea();
      if (submitActionInput) submitActionInput.value = 'submit_for_review';
    });
  }

  if (workForm) {
    workForm.addEventListener('submit', function(e) {
      syncEditorToTextarea();
      const action = submitActionInput ? submitActionInput.value : 'submit_for_review';

      if (action === 'save_draft') {
        if (inputCoverImg && inputCoverImg.files && inputCoverImg.files.length > 0) {
          const file = inputCoverImg.files[0];
          if (file.size > 2 * 1024 * 1024) {
            e.preventDefault();
            const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
            if (coverDropzone) {
              coverDropzone.classList.remove('is-success');
              coverDropzone.classList.add('is-error');
              coverDropzone.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            if (fbCoverImg) {
              fbCoverImg.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Image is not suitable (' + sizeMB + ' MB). Cover image must be 2 MB or less.';
              fbCoverImg.classList.add('is-visible');
            }
            openImageLimitModal(file, 'cover');
            return false;
          }
        }
        if (!hasEditorContent()) {
          e.preventDefault();
          if (fbContent) {
            fbContent.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Please add some content before saving as a draft.';
            fbContent.classList.add('is-visible');
          }
          if (editorContainer) {
            editorContainer.classList.add('is-invalid');
            editorContainer.classList.remove('is-valid');
          }
          if (editorEl) {
            editorEl.focus();
            editorEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
          return false;
        }
        isSubmitting = true;
        return true;
      }

      // Submitting for review enforces full validation
      const isTitleOk = validateTitle(true);
      const isCatOk = validateCategory(true);
      const isContentOk = validateContent(true);
      const isImgOk = validateCoverImage(true);

      if (!isTitleOk || !isCatOk || !isContentOk || !isImgOk) {
        e.preventDefault();
        if (!isTitleOk && inputTitle) {
          inputTitle.focus();
        } else if (!isCatOk && selectCat) {
          selectCat.focus();
        } else if (!isContentOk && editorEl) {
          editorEl.focus();
        } else if (!isImgOk && inputCoverImg) {
          inputCoverImg.focus();
          inputCoverImg.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        return false;
      }
      isSubmitting = true;
    });
  }

  function openUnsavedModal(url) {
    pendingNavUrl = url;
    if (unsavedModal) {
      unsavedModal.classList.add('is-open');
      unsavedModal.setAttribute('aria-hidden', 'false');
      document.body.classList.add('sub-modal-open');
    }
  }

  function closeUnsavedModal() {
    pendingNavUrl = null;
    if (unsavedModal) {
      unsavedModal.classList.remove('is-open');
      unsavedModal.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('sub-modal-open');
    }
  }

  function shouldWarnUnsaved() {
    if (isSubmitting) return false;
    const submitPanel = document.getElementById('panel-submit');
    if (!submitPanel || !submitPanel.classList.contains('active')) return false;
    return isEditing || isFormDirty();
  }

  if (unsavedStayBtn) {
    unsavedStayBtn.addEventListener('click', function(e) {
      if (e) e.preventDefault();
      closeUnsavedModal();
      if (editorEl) editorEl.focus();
    });
  }

  if (unsavedLeaveBtn) {
    unsavedLeaveBtn.addEventListener('click', function(e) {
      if (e) e.preventDefault();
      isSubmitting = true;
      const targetUrl = pendingNavUrl || 'mycorner?tab=submissions';
      closeUnsavedModal();
      window.location.href = targetUrl;
    });
  }

  const isDraftEditing = <?= ($editing_id !== '' && ($editing_sub['status'] ?? '') === 'Draft') ? 'true' : 'false' ?>;

  if (unsavedSaveBtn) {
    unsavedSaveBtn.addEventListener('click', function(e) {
      if (e) e.preventDefault();
      syncEditorToTextarea();

      if (isDraftEditing) {
        // If editing a draft, saving changes directly saves to drafts
        if (!hasEditorContent()) {
          closeUnsavedModal();
          if (fbContent) {
            fbContent.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Please add some content before saving as a draft.';
            fbContent.classList.add('is-visible');
          }
          if (editorContainer) {
            editorContainer.classList.add('is-invalid');
          }
          if (editorEl) {
            editorEl.focus();
            editorEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
          return;
        }
        if (submitActionInput) submitActionInput.value = 'save_draft';
        isSubmitting = true;
        closeUnsavedModal();
        if (workForm) {
          if (typeof workForm.requestSubmit === 'function') {
            workForm.requestSubmit();
          } else {
            workForm.submit();
          }
        }
        return;
      }

      const isTitleOk = validateTitle(true);
      const isCatOk = validateCategory(true);
      const isContentOk = validateContent(true);

      if (!isTitleOk || !isCatOk || !isContentOk) {
        // If user hasn't completed all submission requirements for a new piece, save safely as draft!
        if (!isEditing) {
          if (!hasEditorContent()) {
            closeUnsavedModal();
            if (fbContent) {
              fbContent.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Please add some content before saving as a draft.';
              fbContent.classList.add('is-visible');
            }
            if (editorContainer) {
              editorContainer.classList.add('is-invalid');
            }
            if (editorEl) {
              editorEl.focus();
              editorEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
          }
          if (submitActionInput) submitActionInput.value = 'save_draft';
          isSubmitting = true;
          closeUnsavedModal();
          if (workForm) {
            if (typeof workForm.requestSubmit === 'function') {
              workForm.requestSubmit();
            } else {
              workForm.submit();
            }
          }
          return;
        }

        // Editing revision: highlight first invalid field
        closeUnsavedModal();
        if (!isTitleOk && inputTitle) {
          inputTitle.focus();
        } else if (!isCatOk && selectCat) {
          selectCat.focus();
        } else if (!isContentOk && editorEl) {
          editorEl.focus();
        }
        return;
      }

      if (submitActionInput) submitActionInput.value = 'submit_for_review';
      isSubmitting = true;
      closeUnsavedModal();
      if (workForm) {
        if (typeof workForm.requestSubmit === 'function') {
          workForm.requestSubmit();
        } else {
          workForm.submit();
        }
      }
    });
  }

  if (unsavedModal) {
    unsavedModal.addEventListener('click', function(e) {
      if (e.target === unsavedModal) closeUnsavedModal();
    });
  }

  // Intercept all navigation links across the page in CAPTURE phase so custom box appears
  document.addEventListener('click', function(e) {
    if (!shouldWarnUnsaved()) return;

    const link = e.target.closest('a');
    if (!link) return;

    // Ignore links inside the unsaved modal itself
    if (link.closest('#unsavedChangesModal')) return;

    const href = link.getAttribute('href');
    if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;
    if (link.getAttribute('target') === '_blank') return;

    // Intercept this navigation and show our custom modal!
    e.preventDefault();
    e.stopPropagation();
    e.stopImmediatePropagation();
    openUnsavedModal(link.href);
  }, true);

  // Guard browser history / back button with custom modal instead of native unload
  try {
    if (window.history && window.history.pushState) {
      window.history.pushState({ awisNavGuard: true }, '');
      window.addEventListener('popstate', function(e) {
        if (!isSubmitting && shouldWarnUnsaved()) {
          // Re-push state so page doesn't unload abruptly
          window.history.pushState({ awisNavGuard: true }, '');
          openUnsavedModal('mycorner?tab=submissions');
        }
      });
    }
  } catch (err) {}

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && unsavedModal && unsavedModal.classList.contains('is-open')) {
      closeUnsavedModal();
    }
  });
})();

(function() {
  const reqModal = document.getElementById('requestEditModal');
  const reqSubId = document.getElementById('reqEditSubId');
  const reqSubTitle = document.getElementById('reqEditSubTitle');
  const reqReason = document.getElementById('reqEditReason');
  const reqCancel = document.getElementById('reqEditCancelBtn');
  if (!reqModal) return;

  function openReqModal(subId, title) {
    if (reqSubId) reqSubId.value = subId || '';
    if (reqSubTitle) reqSubTitle.textContent = title ? ('Work: ' + title) : 'Coordinator & Admin approval required';
    if (reqReason) reqReason.value = '';
    reqModal.classList.add('is-open');
    reqModal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('sub-modal-open');
  }

  function closeReqModal() {
    reqModal.classList.remove('is-open');
    reqModal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('sub-modal-open');
  }

  document.addEventListener('click', function(e) {
    const btn = e.target.closest('.btn-req-edit');
    if (btn) {
      e.preventDefault();
      openReqModal(btn.getAttribute('data-sub-id'), btn.getAttribute('data-sub-title'));
    }
  });

  if (reqCancel) reqCancel.addEventListener('click', closeReqModal);
  reqModal.addEventListener('click', function(e) {
    if (e.target === reqModal) closeReqModal();
  });
  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && reqModal.classList.contains('is-open')) closeReqModal();
  });
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
