<?php
declare(strict_types=1);

function bbls_c16_ensure_schema(mysqli $conn): bool
{
    static $ran = false;
    static $ok = false;
    if ($ran) {
        return $ok;
    }
    $ran = true;

    $uploadDir = dirname(__DIR__) . '/uploads/bbls_c16';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
    $htaccess = $uploadDir . '/.htaccess';
    if (is_dir($uploadDir) && !is_file($htaccess)) {
        @file_put_contents(
            $htaccess,
            "# Block direct HTTP access.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
        );
    }

    $sql = "CREATE TABLE IF NOT EXISTS `bbls_c16_applications` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `user_id` varchar(80) NOT NULL,
      `reference_id` varchar(28) NOT NULL,
      `title` varchar(30) NOT NULL DEFAULT '',
      `first_name` varchar(120) NOT NULL,
      `last_name` varchar(120) NOT NULL,
      `gender` varchar(20) NOT NULL DEFAULT '',
      `date_of_birth` date DEFAULT NULL,
      `nationality` varchar(80) NOT NULL DEFAULT '',
      `phone` varchar(40) NOT NULL DEFAULT '',
      `whatsapp` varchar(80) NOT NULL DEFAULT '',
      `email` varchar(150) NOT NULL,
      `address` text,
      `french_proof_type` varchar(40) NOT NULL DEFAULT '',
      `cv_file` varchar(255) NOT NULL DEFAULT '',
      `passport_file` varchar(255) NOT NULL DEFAULT '',
      `photo_file` varchar(255) NOT NULL DEFAULT '',
      `french_file` varchar(255) NOT NULL DEFAULT '',
      `status` enum('pending','under_review','approved','rejected') NOT NULL DEFAULT 'pending',
      `source` varchar(20) NOT NULL DEFAULT 'public',
      `admin_notes` text DEFAULT NULL,
      `emailed_at` datetime DEFAULT NULL,
      `email_attempted_at` datetime DEFAULT NULL,
      `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
      `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
      PRIMARY KEY (`id`),
      UNIQUE KEY `reference_id` (`reference_id`),
      UNIQUE KEY `user_id` (`user_id`),
      KEY `status` (`status`),
      KEY `email` (`email`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    if (!$conn->query($sql)) {
        error_log('bbls_c16_ensure_schema failed: ' . $conn->error);
        $ok = false;

        return false;
    }

    $ok = true;

    return true;
}

const BBLS_C16_APPROVAL_TO = 'info@bblslawfirm.ca';
const BBLS_C16_APPROVAL_CC = 'jobs@visaconsultantcanada.ca';

function bbls_c16_program_title(): string
{
    return 'BBLS IMMIGRATION LAW FIRM INC. – WORK IN CANADA THROUGH THE FRANCOPHONE MOBILITY PROGRAM (C16)';
}

/** @return array<string,string> */
function bbls_c16_approval_to_options(): array
{
    return [
        BBLS_C16_APPROVAL_TO => BBLS_C16_APPROVAL_TO,
    ];
}

function bbls_c16_approval_cc_email(): string
{
    return BBLS_C16_APPROVAL_CC;
}

/**
 * @param mixed $raw
 * @return list<string>
 */
function bbls_c16_normalize_approval_recipients($raw): array
{
    $allowed = array_keys(bbls_c16_approval_to_options());
    $default = [BBLS_C16_APPROVAL_TO];
    $picked = [];
    if (is_string($raw)) {
        $raw = [$raw];
    }
    if (!is_array($raw)) {
        return $default;
    }
    foreach ($raw as $email) {
        if (!is_string($email)) {
            continue;
        }
        $email = strtolower(trim($email));
        if (in_array($email, $allowed, true) && !in_array($email, $picked, true)) {
            $picked[] = $email;
        }
    }

    return $picked !== [] ? $picked : $default;
}

function bbls_c16_recipients_prefs_path(): string
{
    return dirname(__DIR__) . '/logs/bbls_c16_mail_recipients.json';
}

/** @return list<string> */
function bbls_c16_load_recipient_prefs(): array
{
    $path = bbls_c16_recipients_prefs_path();
    if (!is_file($path)) {
        return bbls_c16_normalize_approval_recipients(null);
    }
    $json = json_decode((string) file_get_contents($path), true);

    return bbls_c16_normalize_approval_recipients(is_array($json) ? ($json['to'] ?? []) : []);
}

/** @param list<string> $recipients */
function bbls_c16_save_recipient_prefs(array $recipients): void
{
    $dir = dirname(bbls_c16_recipients_prefs_path());
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    file_put_contents(
        bbls_c16_recipients_prefs_path(),
        json_encode([
            'to' => bbls_c16_normalize_approval_recipients($recipients),
            'cc' => bbls_c16_approval_cc_email(),
        ], JSON_PRETTY_PRINT),
        LOCK_EX
    );
}

/** @return array<string,string> */
function bbls_c16_french_proof_types(): array
{
    return [
        'tcf_tef' => 'TCF Canada or TEF Canada (min. NCLC 5 speaking & listening)',
        'academic_french' => 'Academic documents in French (diploma / transcripts / certificate of French instruction)',
    ];
}

/**
 * @param array<string,mixed> $row
 * @return array{labels:array<string,string>, files:array<string,string>}
 */
function bbls_c16_application_email_payload(array $row): array
{
    $proofTypes = bbls_c16_french_proof_types();
    $proofKey = (string) ($row['french_proof_type'] ?? '');

    return [
        'labels' => [
            'Program' => bbls_c16_program_title(),
            'Reference' => (string) ($row['reference_id'] ?? ''),
            'Title' => (string) ($row['title'] ?? ''),
            'First name' => (string) ($row['first_name'] ?? ''),
            'Last name' => (string) ($row['last_name'] ?? ''),
            'Gender' => (string) ($row['gender'] ?? ''),
            'Date of birth' => (string) ($row['date_of_birth'] ?? ''),
            'Nationality' => (string) ($row['nationality'] ?? ''),
            'Phone' => (string) ($row['phone'] ?? ''),
            'WhatsApp' => (string) ($row['whatsapp'] ?? ''),
            'Email' => (string) ($row['email'] ?? ''),
            'Address' => (string) ($row['address'] ?? ''),
            'French proof type' => $proofTypes[$proofKey] ?? $proofKey,
            'Status' => (string) ($row['status'] ?? ''),
        ],
        'files' => [
            'cv' => (string) ($row['cv_file'] ?? ''),
            'passport' => (string) ($row['passport_file'] ?? ''),
            'photo' => (string) ($row['photo_file'] ?? ''),
            'french' => (string) ($row['french_file'] ?? ''),
        ],
    ];
}

/**
 * @param array<string,mixed> $row
 * @param list<string>|null $toEmails
 * @return array{ok:bool, error?:string, recipients?:list<string>, applicant_ok?:bool, applicant_error?:string, applicant_skipped?:bool}
 */
function bbls_c16_send_approved_application(array $row, ?array $toEmails = null, bool $notifyCandidate = true): array
{
    try {
        require_once __DIR__ . '/mail_smtp.php';
        $recipients = bbls_c16_normalize_approval_recipients($toEmails ?? bbls_c16_load_recipient_prefs());
        $primary = $recipients[0];
        $extraTo = array_slice($recipients, 1);
        $cc = array_values(array_unique(array_merge($extraTo, [bbls_c16_approval_cc_email()])));

        $payload = bbls_c16_application_email_payload($row);
        $esc = static function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        };
        $body = '<div style="font-family:Arial,sans-serif;color:#111;line-height:1.45">';
        $body .= '<h2 style="margin:0 0 8px">Approved BBLS Francophone Mobility (C16) application</h2>';
        $body .= '<p style="margin:0 0 14px">' . $esc(bbls_c16_program_title()) . '</p>';
        $body .= '<p style="color:#64748b;font-size:13px">To: ' . $esc(implode(', ', $recipients))
            . '<br>CC: ' . $esc(bbls_c16_approval_cc_email()) . '</p>';
        $body .= '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:720px">';
        foreach ($payload['labels'] as $label => $value) {
            $body .= '<tr><td style="border:1px solid #ccc;font-weight:700;width:220px;background:#f6f6f6">'
                . $esc($label) . '</td><td style="border:1px solid #ccc">' . nl2br($esc((string) $value)) . '</td></tr>';
        }
        $body .= '</table></div>';

        $root = dirname(__DIR__);
        $labels = [
            'cv' => 'Resume-CV',
            'passport' => 'Passport-data-page',
            'photo' => 'Passport-photograph',
            'french' => 'French-language-proof',
        ];
        $attachments = [];
        foreach ($labels as $key => $label) {
            $rel = str_replace('\\', '/', (string) ($payload['files'][$key] ?? ''));
            if ($rel === '' || str_contains($rel, '..')) {
                continue;
            }
            $path = $root . '/' . ltrim($rel, '/');
            if (!is_file($path)) {
                continue;
            }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $attachments[] = [
                'path' => $path,
                'name' => $label . ($ext !== '' ? '.' . $ext : ''),
            ];
        }

        $reference = (string) ($row['reference_id'] ?? '');
        $name = trim((string) ($row['title'] ?? '') . ' ' . (string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
        $replyTo = trim((string) ($row['email'] ?? ''));
        if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $replyTo = '';
        }

        $result = sendSMTPMailDetailed(
            $primary,
            'Approved BBLS C16 application ' . $reference . ' — ' . $name,
            $body,
            $attachments,
            [],
            static function () {
                $mail = xander_create_phpmailer_applicant_sender();
                $mail->isHTML(true);
                $mail->CharSet = 'UTF-8';

                return $mail;
            },
            $cc,
            $replyTo !== '' ? $replyTo : null
        );

        if (empty($result['ok'])) {
            $err = (string) ($result['error'] ?? 'send failed');
            @file_put_contents(
                $root . '/logs/bbls_c16_email.log',
                date('c') . ' approval ' . $reference . ' ' . $err . PHP_EOL,
                FILE_APPEND
            );

            return ['ok' => false, 'error' => $err, 'recipients' => $recipients];
        }

        if (!$notifyCandidate) {
            return ['ok' => true, 'recipients' => $recipients, 'applicant_ok' => true, 'applicant_skipped' => true];
        }

        $applicantNotify = bbls_c16_notify_applicant($row, 'approved');
        if (empty($applicantNotify['ok'])) {
            @file_put_contents(
                $root . '/logs/bbls_c16_email.log',
                date('c') . ' approval_applicant ' . $reference . ' ' . ($applicantNotify['error'] ?? 'send failed') . PHP_EOL,
                FILE_APPEND
            );

            return [
                'ok' => true,
                'recipients' => $recipients,
                'applicant_ok' => false,
                'applicant_error' => (string) ($applicantNotify['error'] ?? 'candidate email failed'),
            ];
        }

        return ['ok' => true, 'recipients' => $recipients, 'applicant_ok' => true];
    } catch (Throwable $e) {
        error_log('bbls c16 approval email failed: ' . $e->getMessage());

        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * @param list<string> $allowedExt
 */
function bbls_c16_store_upload(?array $file, string $prefix, array $allowedExt, bool $required): string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            throw new RuntimeException('Please attach every required document.');
        }

        return '';
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('A document could not be uploaded. Please try again.');
    }
    if ((int) ($file['size'] ?? 0) > 8 * 1024 * 1024) {
        throw new RuntimeException('Each document must be 8 MB or smaller.');
    }
    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        throw new RuntimeException('Invalid file type for ' . $prefix . '. Allowed: ' . strtoupper(implode(', ', $allowedExt)) . '.');
    }
    $dir = dirname(__DIR__) . '/uploads/bbls_c16';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not store the documents.');
    }
    $name = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not store the documents.');
    }

    return 'uploads/bbls_c16/' . $name;
}

/**
 * Notify the candidate about a submission or status change.
 *
 * @param array<string,mixed> $row
 * @return array{ok:bool, error?:string, skipped?:bool}
 */
function bbls_c16_notify_applicant(array $row, string $stage): array
{
    try {
        require_once __DIR__ . '/mail_smtp.php';
        $to = trim((string) ($row['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Candidate email is missing', 'skipped' => true];
        }

        $esc = static function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        };
        $reference = (string) ($row['reference_id'] ?? '');
        $name = trim((string) ($row['title'] ?? '') . ' ' . (string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
        if ($name === '') {
            $name = 'Candidate';
        }
        $program = bbls_c16_program_title();
        $stage = strtolower(trim($stage));

        $subjects = [
            'submitted' => 'We received your BBLS C16 application ' . $reference,
            'pending' => 'BBLS C16 application ' . $reference . ' is pending review',
            'under_review' => 'BBLS C16 application ' . $reference . ' is under review',
            'approved' => 'Your BBLS C16 application ' . $reference . ' has been approved',
            'rejected' => 'Update on your BBLS C16 application ' . $reference,
        ];
        $headlines = [
            'submitted' => 'Application received',
            'pending' => 'Application pending',
            'under_review' => 'Application under review',
            'approved' => 'Application approved',
            'rejected' => 'Application update',
        ];
        $messages = [
            'submitted' => 'Thank you. Your BBLS Francophone Mobility (C16) application and documents have been received. Our team will review them and contact you at this email address.',
            'pending' => 'Your application is currently marked as pending. We will continue reviewing your file and update you by email.',
            'under_review' => 'Your application is now under review. We are checking your details and supporting documents.',
            'approved' => 'Good news — your application has been approved. Your package has been forwarded to BBLS Immigration Law Firm Inc. for the next step. Please keep this reference for your records.',
            'rejected' => 'After review, your application was not approved at this time. If you have questions, reply to this email and include your reference number.',
        ];
        if (!isset($subjects[$stage], $messages[$stage])) {
            return ['ok' => false, 'error' => 'Unknown applicant stage: ' . $stage];
        }

        $body = '<div style="font-family:Arial,sans-serif;color:#111;line-height:1.55">';
        $body .= '<h2 style="margin:0 0 10px">' . $esc($headlines[$stage]) . '</h2>';
        $body .= '<p>Dear ' . $esc($name) . ',</p>';
        $body .= '<p>' . $esc($messages[$stage]) . '</p>';
        $body .= '<p style="margin:16px 0 6px;color:#64748b;font-size:13px">Program</p>';
        $body .= '<p style="margin:0 0 14px">' . $esc($program) . '</p>';
        $body .= '<p style="margin:0 0 6px;color:#64748b;font-size:13px">Reference</p>';
        $body .= '<p style="font-size:18px;font-weight:700;letter-spacing:.04em;margin:0 0 16px">' . $esc($reference) . '</p>';
        if ($stage === 'approved') {
            $body .= '<p>If you need anything further, reply to this email or contact <a href="mailto:'
                . $esc(BBLS_C16_APPROVAL_CC) . '">' . $esc(BBLS_C16_APPROVAL_CC) . '</a>.</p>';
        } else {
            $body .= '<p>We will email you again when your application status changes.</p>';
        }
        $body .= '<p style="margin-top:18px">Parrot Canada Visa Consultant<br>on behalf of BBLS Immigration Law Firm Inc.</p>';
        $body .= '</div>';

        $result = sendSMTPMailDetailed(
            $to,
            $subjects[$stage],
            $body,
            [],
            [],
            static function () {
                $mail = xander_create_phpmailer_applicant_sender();
                $mail->isHTML(true);
                $mail->CharSet = 'UTF-8';

                return $mail;
            },
            [],
            BBLS_C16_APPROVAL_CC
        );

        $root = dirname(__DIR__);
        if (empty($result['ok'])) {
            $err = (string) ($result['error'] ?? 'send failed');
            @file_put_contents(
                $root . '/logs/bbls_c16_email.log',
                date('c') . ' applicant_' . $stage . ' ' . $reference . ' ' . $err . PHP_EOL,
                FILE_APPEND
            );

            return ['ok' => false, 'error' => $err];
        }

        return ['ok' => true];
    } catch (Throwable $e) {
        error_log('bbls c16 applicant notify failed: ' . $e->getMessage());

        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * @param array<string,string> $application
 * @param array<string,string> $files
 * @return array{ok:bool, error?:string, office?:array, applicant?:array}
 */
function bbls_c16_email_application_copy(array $application, array $files, bool $notifyCandidate = true): array
{
    try {
        require_once __DIR__ . '/mail_smtp.php';
        $esc = static function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        };
        $body = '<div style="font-family:Arial,sans-serif;color:#111;line-height:1.45">';
        $body .= '<h2 style="margin:0 0 8px">BBLS Francophone Mobility (C16) application received</h2>';
        $body .= '<p style="margin:0 0 14px">' . $esc(bbls_c16_program_title()) . '</p>';
        $body .= '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:720px">';
        foreach ($application as $label => $value) {
            $body .= '<tr><td style="border:1px solid #ccc;font-weight:700;width:220px;background:#f6f6f6">'
                . $esc($label) . '</td><td style="border:1px solid #ccc">' . nl2br($esc($value)) . '</td></tr>';
        }
        $body .= '</table></div>';

        $root = dirname(__DIR__);
        $labels = [
            'cv' => 'Resume-CV',
            'passport' => 'Passport-data-page',
            'photo' => 'Passport-photograph',
            'french' => 'French-language-proof',
        ];
        $attachments = [];
        foreach ($labels as $key => $label) {
            $rel = str_replace('\\', '/', (string) ($files[$key] ?? ''));
            if ($rel === '' || str_contains($rel, '..')) {
                continue;
            }
            $path = $root . '/' . ltrim($rel, '/');
            if (!is_file($path)) {
                continue;
            }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $attachments[] = [
                'path' => $path,
                'name' => $label . ($ext !== '' ? '.' . $ext : ''),
            ];
        }

        $reference = (string) ($application['Reference'] ?? '');
        $name = trim((string) ($application['First name'] ?? '') . ' ' . (string) ($application['Last name'] ?? ''));
        $replyTo = trim((string) ($application['Email'] ?? ''));
        $mailer = static function () {
            $mail = xander_create_phpmailer_applicant_sender();
            $mail->isHTML(true);
            $mail->CharSet = 'UTF-8';

            return $mail;
        };
        $result = sendSMTPMailDetailed(
            BBLS_C16_APPROVAL_TO,
            'BBLS C16 application ' . $reference . ' — ' . $name,
            $body,
            $attachments,
            [],
            $mailer,
            [BBLS_C16_APPROVAL_CC],
            $replyTo !== '' ? $replyTo : null
        );
        $confirm = ['ok' => true, 'skipped' => true];
        if ($notifyCandidate) {
            $confirm = bbls_c16_notify_applicant(
                [
                    'email' => $replyTo,
                    'reference_id' => $reference,
                    'title' => (string) ($application['Title'] ?? ''),
                    'first_name' => (string) ($application['First name'] ?? ''),
                    'last_name' => (string) ($application['Last name'] ?? ''),
                ],
                'submitted'
            );
        }
        $log = '';
        if (empty($result['ok'])) {
            $log .= date('c') . ' office ' . $reference . ' ' . ($result['error'] ?? 'send failed') . PHP_EOL;
        }
        if ($notifyCandidate && empty($confirm['ok'])) {
            $log .= date('c') . ' applicant_submitted ' . $reference . ' ' . ($confirm['error'] ?? 'send failed') . PHP_EOL;
        }
        if ($log !== '') {
            @file_put_contents($root . '/logs/bbls_c16_email.log', $log, FILE_APPEND);
        }

        return [
            'ok' => !empty($result['ok']) && (!$notifyCandidate || !empty($confirm['ok'])),
            'office' => $result,
            'applicant' => $confirm,
        ];
    } catch (Throwable $e) {
        error_log('bbls c16 application email failed: ' . $e->getMessage());

        return ['ok' => false, 'error' => $e->getMessage()];
    }
}
