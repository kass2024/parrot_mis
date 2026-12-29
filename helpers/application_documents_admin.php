<?php
declare(strict_types=1);

/**
 * Student Application Report — admin document upload/replace + missing-doc notifications.
 */

require_once __DIR__ . '/env_load.php';
require_once __DIR__ . '/student_status_notify.php';
require_once __DIR__ . '/marketing_brochure_send.php';
require_once __DIR__ . '/secure_file.php';
require_once __DIR__ . '/missing_document_notification_history.php';

/** Ensure the 5 newer document columns exist on student_applications (safe to call repeatedly). */
function pcvc_app_ensure_document_columns(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $cols = [
        'masters_certificate'         => "ALTER TABLE `student_applications` ADD COLUMN `masters_certificate` VARCHAR(500) NULL DEFAULT NULL",
        'masters_transcripts'         => "ALTER TABLE `student_applications` ADD COLUMN `masters_transcripts` TEXT NULL DEFAULT NULL",
        'bachelors_degree'            => "ALTER TABLE `student_applications` ADD COLUMN `bachelors_degree` VARCHAR(500) NULL DEFAULT NULL",
        'secondary_school_reports'    => "ALTER TABLE `student_applications` ADD COLUMN `secondary_school_reports` TEXT NULL DEFAULT NULL",
        'advanced_level_certificates' => "ALTER TABLE `student_applications` ADD COLUMN `advanced_level_certificates` VARCHAR(500) NULL DEFAULT NULL",
    ];
    foreach ($cols as $col => $sql) {
        $chk = @$conn->query("SHOW COLUMNS FROM `student_applications` LIKE '{$col}'");
        if ($chk && $chk->num_rows === 0) {
            @$conn->query($sql);
        }
        if ($chk instanceof mysqli_result) {
            $chk->free();
        }
    }
}

/** @return array<string,array{label:string,column:string,multiple:bool}> */
function pcvc_app_document_types(): array
{
    return [
        'masters_certificate'         => ['label' => 'Master’s Certificate',                                    'column' => 'masters_certificate',         'multiple' => false],
        'masters_transcripts'         => ['label' => 'Master’s Academic Transcripts',                           'column' => 'masters_transcripts',         'multiple' => true],
        'bachelors_degree'            => ['label' => 'Bachelor’s Degree',                                       'column' => 'bachelors_degree',            'multiple' => false],
        'degree_transcripts'          => ['label' => 'Bachelor’s Degree Transcripts',                           'column' => 'degree_transcripts',          'multiple' => true],
        'high_school_degree'          => ['label' => 'Secondary School Diploma (A2)',                           'column' => 'high_school_degree',          'multiple' => false],
        'secondary_school_reports'    => ['label' => 'Secondary School Reports',                                'column' => 'secondary_school_reports',    'multiple' => true],
        'advanced_level_certificates' => ['label' => 'Advanced Level Certificates',                             'column' => 'advanced_level_certificates', 'multiple' => false],
        'cv_resume'                   => ['label' => 'Updated Curriculum Vitae (CV)',                           'column' => 'cv_resume',                   'multiple' => false],
        'passport'                    => ['label' => 'Valid Passport',                                          'column' => 'valid_passport',              'multiple' => false],
        'birth_certificate'           => ['label' => 'Birth Certificate',                                       'column' => 'birth_certificate',           'multiple' => false],
        'personal_statement'          => ['label' => 'Statement of Purpose (SOP) / Personal Statement',         'column' => 'personal_statement',          'multiple' => false],
        'recommendation_letters'      => ['label' => 'Letters of Recommendation (if required)',                 'column' => 'recommendation_letters',      'multiple' => false],
        'english_certificate'         => ['label' => 'English Language Proficiency Certificate (if required)',  'column' => 'english_certificate',         'multiple' => false],
        'payment_proof'               => ['label' => 'Proof of Application Fee Payment (if applicable)',        'column' => 'payment_proof',               'multiple' => false],
    ];
}

function pcvc_app_document_type(string $key): ?array
{
    $types = pcvc_app_document_types();
    return $types[$key] ?? null;
}

/** Whether a stored DB value counts as "uploaded". */
function pcvc_app_document_has_value(mixed $raw, bool $multiple): bool
{
    if ($multiple) {
        if (is_array($raw)) {
            foreach ($raw as $p) {
                if (is_string($p) && trim($p) !== '') {
                    return true;
                }
            }
            return false;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $p) {
                    if (is_string($p) && trim($p) !== '') {
                        return true;
                    }
                }
            }
        }
        return false;
    }
    return is_string($raw) && trim($raw) !== '';
}

/**
 * Build documents payload for API (paths + metadata for UI).
 *
 * @return array{items:array<int,array>,definitions:array<string,array>}
 */
function pcvc_app_documents_for_view(array $appRow): array
{
    $items = [];
    foreach (pcvc_app_document_types() as $key => $def) {
        $col = $def['column'];
        $raw = $appRow[$col] ?? null;
        $paths = [];
        $urls  = [];
        if ($def['multiple']) {
            $arr = is_array($raw) ? $raw : json_decode((string) $raw, true);
            if (is_array($arr)) {
                foreach ($arr as $p) {
                    if (is_string($p) && trim($p) !== '') {
                        $paths[] = $p;
                        $urls[]  = pcvc_secure_file_url($p);
                    }
                }
            }
        } elseif (is_string($raw) && trim($raw) !== '') {
            $paths[] = $raw;
            $urls[]  = pcvc_secure_file_url($raw);
        }
        $items[] = [
            'key'      => $key,
            'label'    => $def['label'],
            'column'   => $col,
            'multiple' => $def['multiple'],
            'paths'    => $paths,
            'urls'     => $urls,
            'present'  => count($paths) > 0,
        ];
    }
    return ['items' => $items, 'definitions' => pcvc_app_document_types()];
}

/**
 * Upload or replace one document for an application (all logged-in admins).
 *
 * @return array{ok:bool,path?:string,documents?:array,error?:string}
 */
function pcvc_app_replace_document(mysqli $conn, int $applicationId, string $docKey, array $file): array
{
    pcvc_app_ensure_document_columns($conn);
    $def = pcvc_app_document_type($docKey);
    if (!$def) {
        return ['ok' => false, 'error' => 'Unknown document type.'];
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Upload failed or no file selected.'];
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }
    $orig = (string) ($file['name'] ?? 'document');
    $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx'];
    if (!in_array($ext, $allowed, true)) {
        return ['ok' => false, 'error' => 'Allowed types: PDF, JPG, PNG, WEBP, DOC, DOCX.'];
    }
    if (($file['size'] ?? 0) > 15 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'File must be 15 MB or smaller.'];
    }

    $stmt = $conn->prepare('SELECT id FROM student_applications WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $applicationId);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$exists) {
        return ['ok' => false, 'error' => 'Application not found.'];
    }

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
    $safeBase = preg_replace('/[^a-zA-Z0-9._-]+/', '_', pathinfo($orig, PATHINFO_FILENAME)) ?: 'document';
    $filename = time() . '_' . $applicationId . '_' . $docKey . '_' . $safeBase . '.' . $ext;
    $absPath  = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($tmp, $absPath)) {
        return ['ok' => false, 'error' => 'Could not save file on server.'];
    }
    $relPath = 'uploads/' . $filename;

    $col = $def['column'];
    if ($def['multiple']) {
        $json = json_encode([$relPath], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sql  = "UPDATE student_applications SET `$col` = ? WHERE id = ? LIMIT 1";
        $u = $conn->prepare($sql);
        $u->bind_param('si', $json, $applicationId);
    } else {
        $sql = "UPDATE student_applications SET `$col` = ? WHERE id = ? LIMIT 1";
        $u = $conn->prepare($sql);
        $u->bind_param('si', $relPath, $applicationId);
    }
    if (!$u || !$u->execute()) {
        @unlink($absPath);
        return ['ok' => false, 'error' => 'Database update failed.'];
    }
    $u->close();

    $stmt2 = $conn->prepare('SELECT * FROM student_applications WHERE id = ? LIMIT 1');
    $stmt2->bind_param('i', $applicationId);
    $stmt2->execute();
    $row = $stmt2->get_result()->fetch_assoc();
    $stmt2->close();

    $docPayload = $row ? pcvc_app_documents_for_view($row) : ['items' => [], 'definitions' => pcvc_app_document_types()];

    return [
        'ok'        => true,
        'path'      => $relPath,
        'documents' => $docPayload['items'],
    ];
}

/**
 * Notify student about missing documents via WhatsApp template + email.
 *
 * @param array<int,string> $missingKeys
 * @return array{ok:bool,whatsapp:array,email:array,error?:string}
 */
function pcvc_app_notify_missing_documents(
    mysqli $conn,
    int $applicationId,
    array $missingKeys,
    string $customNote = '',
    bool $sendWhatsapp = true,
    bool $sendEmail = true,
    string $overridePhone = '',
    string $overrideEmail = '',
    string $customMessage = '',
    int $initiatedByAdminId = 0
): array {
    if (!$sendWhatsapp && !$sendEmail) {
        return ['ok' => false, 'error' => 'Select WhatsApp and/or email.', 'whatsapp' => [], 'email' => []];
    }

    $stmt = $conn->prepare(
        'SELECT id, first_name, last_name, email, area_code, phone_number, emergency_area_code, emergency_phone_number
         FROM student_applications WHERE id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $applicationId);
    $stmt->execute();
    $app = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$app) {
        return ['ok' => false, 'error' => 'Application not found.', 'whatsapp' => [], 'email' => []];
    }

    $types = pcvc_app_document_types();
    $labels = [];
    foreach ($missingKeys as $key) {
        $key = (string) $key;
        if (isset($types[$key])) {
            $labels[] = $types[$key]['label'];
        }
    }
    if (!$labels) {
        return ['ok' => false, 'error' => 'Select at least one missing document.', 'whatsapp' => [], 'email' => []];
    }

    $name = trim((string) ($app['first_name'] ?? '') . ' ' . (string) ($app['last_name'] ?? ''));
    if ($name === '') {
        $name = 'Applicant';
    }

    // Resolve recipients (admin-overridden values win over DB values)
    $email = trim($overrideEmail);
    if ($email === '') {
        $email = trim((string) ($app['email'] ?? ''));
    }
    $phone = trim($overridePhone);
    if ($phone === '') {
        $phone = trim((string) ($app['area_code'] ?? '') . (string) ($app['phone_number'] ?? ''));
        if ($phone === '') {
            $phone = trim((string) ($app['emergency_area_code'] ?? '') . (string) ($app['emergency_phone_number'] ?? ''));
        }
    }

    $historyId = 0;
    if ($initiatedByAdminId > 0) {
        try {
            $historyId = pcvc_missing_doc_history_begin(
                $conn, $applicationId, $initiatedByAdminId, $name, $labels, $sendWhatsapp, $sendEmail, $phone, $email
            );
        } catch (Throwable $error) {
            error_log('Could not start missing-document notification history (' . $error->getCode() . ').');
            return ['ok' => false, 'error' => 'Notification history is unavailable. Try again shortly.', 'whatsapp' => [], 'email' => []];
        }
    }

    $docList = implode(', ', $labels);
    $portalUrl = pcvc_app_student_portal_url();
    $note = trim($customNote);
    $customMessage = trim($customMessage);

    $waOut = ['sent' => false, 'method' => '', 'error' => '', 'not_on_whatsapp' => false, 'to' => ''];
    $emOut = ['sent' => false, 'error' => ''];

    if ($sendWhatsapp) {
        // Always use the selected missing-document keys for WhatsApp (numbered list + template).
        $waBody = pcvc_app_missing_docs_whatsapp_session_body($name, $docList, $portalUrl, $note);
        if ($customMessage !== '' && $customMessage !== $waBody) {
            $waBody .= "\n\n" . $customMessage;
        }
        $waOut = pcvc_app_send_missing_docs_whatsapp($phone, $name, $docList, $portalUrl, $waBody);

        // If the recipient isn't on WhatsApp, do NOT deliver via WhatsApp.
        // Carry this clearly upstream so the UI can show "Skipped — not on WhatsApp".
        if (!empty($waOut['not_on_whatsapp'])) {
            $waOut['sent']   = false;
            $waOut['method'] = 'skipped';
            if (empty($waOut['error'])) {
                $waOut['error'] = 'This number is not on WhatsApp — message not delivered.';
            }
        }
        pcvc_missing_doc_history_record_result($conn, $historyId, 'whatsapp', $waOut);
    }

    if ($sendEmail) {
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $emOut = ['sent' => false, 'error' => 'Student has no valid email on file.'];
        } else {
            $emOut = [
                'sent'  => pcvc_app_send_missing_docs_email($email, $name, $labels, $portalUrl, $note, $customMessage),
                'error' => '',
            ];
            if (!$emOut['sent']) {
                $emOut['error'] = 'Email could not be sent.';
            }
        }
        pcvc_missing_doc_history_record_result($conn, $historyId, 'email', $emOut);
    }

    $anySent = (!empty($waOut['sent'])) || (!empty($emOut['sent']));
    $errs = [];
    if ($sendWhatsapp && empty($waOut['sent']) && !empty($waOut['error'])) {
        $errs[] = 'WhatsApp: ' . $waOut['error'];
    }
    if ($sendEmail && empty($emOut['sent']) && !empty($emOut['error'])) {
        $errs[] = $emOut['error'];
    }

    return [
        'ok'        => $anySent,
        'whatsapp'  => $waOut,
        'email'     => $emOut,
        'error'     => $anySent ? '' : (implode(' ', $errs) ?: 'Notification failed.'),
    ];
}

function pcvc_app_student_portal_url(): string
{
    $base = trim((string) (function_exists('xander_env_get') ? xander_env_get('APP_PUBLIC_URL') : ''));
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir    = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api/applications.php')), '/');
        $base   = $scheme . '://' . $host . preg_replace('#/api$#', '', $dir);
    }
    return rtrim($base, '/') . '/student/';
}

/** Keycap emoji for 1-9, plain "N." after that. */
function pcvc_app_missing_docs_number_label(int $n): string
{
    return $n >= 1 && $n <= 9 ? ($n . "\u{FE0F}\u{20E3}") : ($n . '.');
}

/**
 * Inline numbered list for template parameter (Meta: no newlines in parameters).
 *
 * @param array<int,string> $docs
 */
function pcvc_app_missing_docs_inline_list(array $docs): string
{
    $parts = [];
    foreach (array_values($docs) as $i => $d) {
        $parts[] = ($i + 1) . '. ' . $d;
    }
    return implode('   ', $parts);
}

/**
 * Beautified numbered WhatsApp message (free-form text, no upload link).
 *
 * @param array<int,string> $docs
 */
function pcvc_app_missing_docs_wa_text(string $name, array $docs): string
{
    $docs = array_values($docs);
    $hi = $name !== '' ? ("\u{1F44B} Hello *" . $name . '*,') : "\u{1F44B} Hello,";

    $lines = [];
    foreach ($docs as $i => $d) {
        $lines[] = pcvc_app_missing_docs_number_label($i + 1) . '  ' . $d;
    }
    $count = count($docs);

    return $hi . "\n\n"
        . 'Thank you for choosing *Parrot Canada Visa Consultant*. We are reviewing your application and still need the following *' . $count . ' document' . ($count === 1 ? '' : 's') . "*:\n\n"
        . implode("\n", $lines) . "\n\n"
        . "\u{1F4CE} *Please send them directly in this WhatsApp chat* by replying here with each file (photo or PDF).\n\n"
        . "If you need help, just reply to this message.\n\n"
        . '— Parrot Canada Visa Consultant';
}

function pcvc_app_missing_docs_whatsapp_session_body(string $name, string $docList, string $portalUrl, string $note): string
{
    $hi = $name !== '' ? ('Hello ' . $name . ',') : 'Hello,';
    $msg  = $hi . "\n\n";
    $msg .= "We are reviewing your application and still need the following document(s):\n";
    $msg .= $docList . "\n\n";
    if ($note !== '') {
        $msg .= $note . "\n\n";
    }
    $msg .= "Please upload them here:\n" . $portalUrl . "\n\n";
    $msg .= "Reply to this message if you need help.\n\n";
    $msg .= "— Parrot Canada Visa Consultant";
    return $msg;
}

/**
 * Heuristic — does this WhatsApp error / status mean the number isn't registered on WhatsApp?
 */
function pcvc_app_whatsapp_response_means_not_registered(array $res): bool
{
    $err    = (string) ($res['error']  ?? '');
    $detail = (string) ($res['detail'] ?? '');
    $blob   = $err . ' ' . $detail;

    // Meta error codes that indicate "recipient is not on WhatsApp"
    foreach (['131026', '131045', '131051', '131047'] as $code) {
        if (strpos($detail, $code) !== false) {
            return true;
        }
    }
    if (stripos($blob, 'not on WhatsApp') !== false) {
        return true;
    }
    if (stripos($blob, 'not a WhatsApp user') !== false) {
        return true;
    }
    if (stripos($blob, 'recipient phone number not in allowed list') !== false) {
        return true;
    }
    return false;
}

/**
 * WhatsApp Cloud API — template first (outside 24h window).
 *
 * @return array{sent:bool,method:string,error:string,detail:string,not_on_whatsapp?:bool,to?:string}
 */
function pcvc_app_send_missing_docs_whatsapp(string $phoneRaw, string $name, string $docList, string $portalUrl, string $sessionBody): array
{
    $token = trim(xander_env_get('WHATSAPP_ACCESS_TOKEN'));
    if ($token === '') {
        $token = trim(xander_env_get('WHATSAPP_TOKEN'));
    }
    $phoneId = trim(xander_env_get('WHATSAPP_PHONE_NUMBER_ID'));
    $empty   = ['sent' => false, 'method' => '', 'error' => '', 'detail' => '', 'not_on_whatsapp' => false, 'to' => ''];
    if ($token === '' || $phoneId === '') {
        $empty['error'] = 'WhatsApp is not configured.';
        return $empty;
    }

    $dcc       = trim(xander_env_get('WHATSAPP_DEFAULT_COUNTRY_CODE'));
    $defaultCc = $dcc !== '' ? $dcc : null;
    $to        = xander_format_phone_for_whatsapp_e164($phoneRaw, $defaultCc);
    if ($to === null || $to === '') {
        $empty['error'] = 'Student phone number is missing or invalid.';
        return $empty;
    }
    $empty['to'] = $to;

    $version = trim(xander_env_get('META_GRAPH_VERSION')) ?: 'v21.0';
    $url     = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($phoneId) . '/messages';

    $tplName = trim(xander_env_get('WHATSAPP_MISSING_DOCS_TEMPLATE_NAME'));
    if ($tplName === '') {
        $tplName = 'pcvc_missing_docs_v2';
    }
    $tplLang = trim(xander_env_get('WHATSAPP_MISSING_DOCS_TEMPLATE_LANG')) ?: 'en';

    $docs = array_values(array_filter(array_map('trim', explode(',', $docList)), static fn(string $d): bool => $d !== ''));
    $numberedText = pcvc_app_missing_docs_wa_text($name, $docs);

    // 1) Numbered free-form message (no link). Delivered only inside the student's 24h window.
    $txtRes = xander_whatsapp_graph_post($url, $token, [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $to,
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => xander_notify_text_clip($numberedText, 4096)],
    ]);
    if ($txtRes['http'] >= 200 && $txtRes['http'] < 300 && xander_whatsapp_response_has_message_id($txtRes['json'])) {
        return ['sent' => true, 'method' => 'text', 'error' => '', 'detail' => '', 'not_on_whatsapp' => false, 'to' => $to];
    }

    // 2) Approved template (works outside the 24h window). Template has no upload link.
    $bodyTexts = [
        pcvc_brochure_wa_sanitize_param($name),
        pcvc_brochure_wa_sanitize_param(pcvc_app_missing_docs_inline_list($docs)),
    ];

    $res = xander_whatsapp_send_template_or_session(
        $to,
        $url,
        $token,
        $tplName,
        $tplLang,
        2,
        $bodyTexts,
        $numberedText
    );

    $sent      = (bool) ($res['sent'] ?? false);
    $method    = (string) ($res['method'] ?? '');
    $errorMsg  = (string) ($res['error']  ?? '');
    $detail    = (string) ($res['detail'] ?? '');
    $notOnWa   = false;
    if (!$sent) {
        $notOnWa = pcvc_app_whatsapp_response_means_not_registered([
            'error'  => $errorMsg,
            'detail' => $detail,
        ]);
        if ($notOnWa && $errorMsg === '') {
            $errorMsg = 'This number is not on WhatsApp — message not delivered.';
        }
    }

    return [
        'sent'            => $sent,
        'method'          => $method,
        'error'           => $errorMsg,
        'detail'          => $detail,
        'not_on_whatsapp' => $notOnWa,
        'to'              => $to,
    ];
}

/**
 * @param array<int,string> $labels
 */
function pcvc_app_send_missing_docs_email(
    string $toEmail,
    string $name,
    array $labels,
    string $portalUrl,
    string $note,
    string $customMessage = ''
): bool {
    try {
        require_once __DIR__ . '/mailer.php';
        $mail = app_mailer();
        $mail->addAddress($toEmail, $name ?: $toEmail);
        $mail->Subject = 'Documents needed for your application — Parrot Canada Visa Consultant';
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

        $listHtml = '<ul style="margin:12px 0;padding-left:20px;line-height:1.6;">';
        foreach ($labels as $lb) {
            $listHtml .= '<li>' . htmlspecialchars($lb, ENT_QUOTES, 'UTF-8') . '</li>';
        }
        $listHtml .= '</ul>';

        $customMessage = trim($customMessage);
        $introHtml = $customMessage !== ''
            ? '<p>' . nl2br(htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8')) . '</p>'
            : '<p>Dear ' . $safeName . ',</p>'
                . '<p>We are reviewing your application and still need the following document(s):</p>';

        $noteHtml = $note !== '' && $note !== $customMessage
            ? '<p style="margin:16px 0;padding:12px;background:#f0f9ff;border-left:4px solid #3661B9;border-radius:6px;">'
                . nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8')) . '</p>'
            : '';

        $mail->Body = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:600px;margin:0 auto;color:#1e293b;line-height:1.6;">'
            . $introHtml
            . '<p><strong>Missing document(s):</strong></p>'
            . $listHtml
            . $noteHtml
            . '<p><a href="' . htmlspecialchars($portalUrl, ENT_QUOTES) . '" style="display:inline-block;background:#427431;color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:700;">Upload documents</a></p>'
            . '<p style="color:#64748b;font-size:13px;">Or copy this link: ' . htmlspecialchars($portalUrl, ENT_QUOTES) . '</p>'
            . '<p>Thank you,<br><strong>Parrot Canada Visa Consultant</strong></p></div>';

        $altIntro = $customMessage !== '' ? $customMessage . "\n\n" : "Dear {$name},\n\n";
        $mail->AltBody = $altIntro
            . 'Missing document(s): ' . implode(', ', $labels) . "\n\n"
            . ($note !== '' && $note !== $customMessage ? $note . "\n\n" : '')
            . "Upload: {$portalUrl}\n";

        $mail->send();
        return true;
    } catch (Throwable $e) {
        error_log('[missing_docs] email: ' . $e->getMessage());
        return false;
    }
}
