<?php
declare(strict_types=1);

/**
 * ============================================================
 * STAFF WARNING LETTER — helper
 * ------------------------------------------------------------
 *  - Auto schema for `staff_warning_letters`
 *  - PDF generator with header.png + footer.png from /cards
 *  - Email (PHPMailer via app_mailer()) and WhatsApp delivery.
 *    WhatsApp sends one text or PDF template message per letter and recipient.
 * ============================================================
 */

require_once __DIR__ . '/env_load.php';
require_once __DIR__ . '/student_status_notify.php'; // xander_whatsapp_* helpers
require_once __DIR__ . '/marketing_brochure_send.php'; // pcvc_brochure_wa_sanitize_param

use Dompdf\Dompdf;
use Dompdf\Options;

/* ============================================================
   SCHEMA BOOTSTRAP
============================================================ */
function pcvc_swl_ensure_schema(mysqli $conn): void
{
    $sql = "
        CREATE TABLE IF NOT EXISTS staff_warning_letters (
            id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            staff_id        INT UNSIGNED NOT NULL,
            staff_name      VARCHAR(255) DEFAULT NULL,
            staff_email     VARCHAR(255) DEFAULT NULL,
            staff_phone     VARCHAR(64)  DEFAULT NULL,
            subject         VARCHAR(255) NOT NULL,
            letter_type     VARCHAR(120) NOT NULL DEFAULT 'Warning letter',
            content_html    MEDIUMTEXT   NOT NULL,
            pdf_path        VARCHAR(500) DEFAULT NULL,
            email_sent      TINYINT(1)   NOT NULL DEFAULT 0,
            email_error     VARCHAR(500) DEFAULT NULL,
            whatsapp_sent   TINYINT(1)   NOT NULL DEFAULT 0,
            whatsapp_method VARCHAR(32)  DEFAULT NULL,
            whatsapp_error  VARCHAR(500) DEFAULT NULL,
            created_by      INT UNSIGNED DEFAULT NULL,
            created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_staff_id (staff_id),
            INDEX idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";
    @$conn->query($sql);

    $col = @$conn->query("SHOW COLUMNS FROM staff_warning_letters LIKE 'letter_type'");
    if ($col && $col->num_rows === 0) {
        @$conn->query("ALTER TABLE staff_warning_letters ADD COLUMN letter_type VARCHAR(120) NOT NULL DEFAULT 'Warning letter' AFTER subject");
    }
    if ($col) {
        $col->free();
    }
}

function pcvc_swl_normalize_letter_type(string $letterType): string
{
    $letterType = trim(preg_replace('/\s+/', ' ', strip_tags($letterType)) ?? '');
    if ($letterType === '') {
        return 'Warning letter';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($letterType, 0, 120);
    }
    return substr($letterType, 0, 120);
}

function pcvc_swl_letter_topic(string $letterType, string $subject): string
{
    $letterType = pcvc_swl_normalize_letter_type($letterType);
    $subject = trim($subject);
    if ($subject === '' || strcasecmp($subject, $letterType) === 0) {
        return $letterType;
    }
    return $letterType . ' — ' . $subject;
}

/* ============================================================
   PUBLIC URL FOR THIS APP (used to make PDF link for WhatsApp)
============================================================ */
function pcvc_swl_public_base_url(): string
{
    $env = trim((string) (function_exists('xander_env_get') ? xander_env_get('APP_PUBLIC_URL') : ''));
    if ($env !== '') {
        return rtrim($env, '/');
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir    = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
    // Strip /api or /helpers tail if present (we want the app root)
    $dir    = preg_replace('#/(api|helpers)$#', '', $dir);
    return rtrim($scheme . '://' . $host . $dir, '/');
}

/* ============================================================
   LOAD STAFF ROW
============================================================ */
function pcvc_swl_load_staff(mysqli $conn, int $staffId): ?array
{
    $stmt = $conn->prepare("
        SELECT id, full_name, first_name, last_name, email, phone_number, position
        FROM admins WHERE id = ? LIMIT 1
    ");
    if (!$stmt) return null;
    $stmt->bind_param('i', $staffId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/* ============================================================
   IMG → DATA URI (so Dompdf inlines images, no remote fetch)
============================================================ */
function pcvc_swl_img_data_uri(string $absPath): string
{
    if (!is_file($absPath)) return '';
    $bin = @file_get_contents($absPath);
    if ($bin === false) return '';
    // Pick MIME from extension first (reliable + no dependency on mime_magic).
    $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION));
    $byExt = [
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'svg'  => 'image/svg+xml',
    ];
    $mime = $byExt[$ext] ?? null;
    if ($mime === null && function_exists('mime_content_type')) {
        $detected = @mime_content_type($absPath);
        if ($detected) $mime = $detected;
    }
    if ($mime === null) $mime = 'image/png';
    return 'data:' . $mime . ';base64,' . base64_encode($bin);
}

/* ============================================================
   BUILD HTML FOR PDF (letterhead + footer)
============================================================ */
function pcvc_swl_build_html(array $staff, string $subject, string $contentHtml, string $referenceCode, string $letterType = 'Warning letter'): string
{
    $cardsDir  = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cards' . DIRECTORY_SEPARATOR;
    $headerUri = pcvc_swl_img_data_uri($cardsDir . 'header.png');
    $footerUri = pcvc_swl_img_data_uri($cardsDir . 'footer.png');
    $signatureUri = pcvc_swl_img_data_uri($cardsDir . 'signature-mac.jpeg');
    if ($signatureUri === '') {
        $signatureUri = pcvc_swl_img_data_uri($cardsDir . 'signature-mac.jpg');
    }
    if ($signatureUri === '') {
        $signatureUri = pcvc_swl_img_data_uri($cardsDir . 'signature-mac.png');
    }
    $name      = htmlspecialchars(trim(($staff['full_name'] ?? '') ?: trim(($staff['first_name'] ?? '') . ' ' . ($staff['last_name'] ?? ''))), ENT_QUOTES, 'UTF-8');
    $position  = htmlspecialchars((string) ($staff['position'] ?? ''), ENT_QUOTES, 'UTF-8');
    $email     = htmlspecialchars((string) ($staff['email'] ?? ''), ENT_QUOTES, 'UTF-8');
    $letterType = pcvc_swl_normalize_letter_type($letterType);
    $typeH     = htmlspecialchars($letterType, ENT_QUOTES, 'UTF-8');
    $subjectH  = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
    $refH      = htmlspecialchars($referenceCode, ENT_QUOTES, 'UTF-8');
    $issuedOn  = date('F j, Y');

    // Use a red circle glyph supported by the PDF font in place of the emoji.
    $bodyHtml = preg_replace(
        '~<[^>]*>(*SKIP)(*F)|(?:\x{1F534}|&#(?:128308|x1f534);)\x{FE0F}?~iu',
        '<span style="color:#c81e32">&#9679;</span>',
        $contentHtml
    ) ?? $contentHtml;

    $css = <<<'CSS'
        @page { margin: 130px 35px 70px 35px; size: A4 portrait; }
        body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 11pt; color: #1f2937; line-height: 1.5; }
        header { position: fixed; top: -120px; left: 0; right: 0; height: 110px; text-align: center; }
        header img { width: 100%; max-height: 110px; }
        footer { position: fixed; bottom: -55px; left: 0; right: 0; height: 50px; text-align: center; }
        footer img { width: 100%; max-height: 45px; }
        .meta { margin-bottom: 14px; }
        .meta-row { margin: 1px 0; }
        .meta-label { color: #6b7280; }
        .ref { float: right; color: #6b7280; font-size: 9.5pt; }
        h1.title {
            font-size: 15pt; margin: 6px 0 12px 0; color: #b91c1c; text-transform: uppercase;
            letter-spacing: 0.04em; text-align: center; border-bottom: 2px solid #b91c1c; padding-bottom: 6px;
        }
        .recipient {
            background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px;
            padding:8px 12px; margin-bottom:12px; font-size: 10.5pt;
        }
        .recipient .name { font-weight: 700; }
        .body { text-align: justify; }
        .body p { margin: 0 0 8px; }
        .body strong { color: #111827; }

        /* Signature stays as one unbreakable unit */
        .signature-block { margin-top: 22px; page-break-inside: avoid; }
        .signature-inner { display: inline-block; min-width: 240px; }
        .signature-img { display: block; height: 60px; margin: 4px 0 -4px 0; }
        .signature-line { border-bottom: 1px solid #111; padding-top: 4px; }
        .signature-name { font-weight: 700; font-size: 11.5pt; padding-top: 4px; }
        .signature-title { font-size: 10pt; color: #374151; margin-top: 2px; line-height: 1.4; }
        .signature-org { font-size: 9.5pt; color: #6b7280; margin-top: 1px; }
    CSS;

    ob_start();
    ?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><style><?= $css ?></style></head>
<body>

<?php if ($headerUri): ?>
<header><img src="<?= $headerUri ?>" alt="Letterhead"></header>
<?php endif; ?>

<?php if ($footerUri): ?>
<footer><img src="<?= $footerUri ?>" alt="Footer"></footer>
<?php endif; ?>

<div class="meta">
    <span class="ref">Ref: <?= $refH ?></span>
    <div class="meta-row"><span class="meta-label">Date:</span> <?= $issuedOn ?></div>
</div>

<h1 class="title"><?= $typeH ?></h1>

<div class="recipient">
    <div class="meta-row"><span class="meta-label">To:</span> <span class="name"><?= $name ?: '[Staff]' ?></span></div>
    <?php if ($position !== ''): ?>
    <div class="meta-row"><span class="meta-label">Position:</span> <?= $position ?></div>
    <?php endif; ?>
    <?php if ($email !== ''): ?>
    <div class="meta-row"><span class="meta-label">Email:</span> <?= $email ?></div>
    <?php endif; ?>
    <div class="meta-row"><span class="meta-label">Subject:</span> <strong><?= $subjectH ?></strong></div>
</div>

<div class="body">
    <?= $bodyHtml ?>
</div>

<div class="signature-block">
    <p style="margin:0 0 4px 0;">Yours sincerely,</p>
    <div class="signature-inner">
        <?php if ($signatureUri !== ''): ?>
        <img src="<?= $signatureUri ?>" alt="Signature" class="signature-img">
        <?php endif; ?>
        <div class="signature-line"></div>
        <div class="signature-name">Prof. Marc-Logan</div>
        <div class="signature-title">Company Advisor and Shareholder</div>
        <div class="signature-org">Parrot Canada Visa Consultant Co. Ltd.</div>
    </div>
</div>

</body>
</html>
    <?php
    return (string) ob_get_clean();
}

/* ============================================================
   RENDER PDF — returns ['path' => relative, 'abs' => absolute, 'filename' => …]
============================================================ */
function pcvc_swl_render_pdf(string $html, int $staffId, string $referenceCode): array
{
    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'warnings';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
    $safeRef  = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $referenceCode) ?: 'WL';
    $filename = 'staff_letter_' . $staffId . '_' . $safeRef . '.pdf';
    $absPath  = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    $relPath  = 'uploads/warnings/' . $filename;

    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $options = new Options([
        'isRemoteEnabled' => true,
        'isHtml5ParserEnabled' => true,
        'defaultFont' => 'DejaVu Sans',
    ]);
    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    file_put_contents($absPath, $dompdf->output());

    return ['abs' => $absPath, 'path' => $relPath, 'filename' => $filename];
}

/* ============================================================
   CC DEFAULTS (override via .env)
============================================================ */
function pcvc_swl_cc_email(): string
{
    $v = trim((string) xander_env_get('STAFF_WARNING_LETTER_CC_EMAIL'));
    return $v !== '' ? $v : 'infos@visaconsultantcanada.com';
}

function pcvc_swl_cc_whatsapp_raw(): string
{
    $v = trim((string) xander_env_get('STAFF_WARNING_LETTER_CC_WHATSAPP'));
    return $v !== '' ? $v : '+1 (438) 290-6688';
}

/* ============================================================
   EMAIL WITH PDF ATTACHMENT
============================================================ */
function pcvc_swl_send_email(string $toEmail, string $toName, string $subject, string $contentHtml, string $pdfAbsPath, string $pdfFilename, string $letterType = 'Warning letter'): array
{
    try {
        require_once __DIR__ . '/mailer.php';
        $letterType = pcvc_swl_normalize_letter_type($letterType);
        $topic = pcvc_swl_letter_topic($letterType, $subject);
        $mail = app_mailer();
        $mail->addAddress($toEmail, $toName ?: $toEmail);
        $mail->Subject = $topic;
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeType = htmlspecialchars($letterType, ENT_QUOTES, 'UTF-8');
        $safeSubj = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');

        $mail->Body = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:640px;margin:0 auto;color:#1e293b;line-height:1.6;">'
            . '<p>Dear ' . ($safeName ?: 'Colleague') . ',</p>'
            . '<p>Please find attached the <strong>' . $safeType . '</strong> regarding: <strong>' . $safeSubj . '</strong>.</p>'
            . '<p>Kindly read the attached letter carefully. If you have any questions, you may reach out directly.</p>'
            . '<p>Regards,<br><strong>Prof. Marc-Logan</strong><br>Company Advisor and Shareholder<br>Parrot Canada Visa Consultant Co. Ltd.</p>'
            . '</div>';
        $mail->AltBody = "Dear {$toName},\n\nPlease find attached the {$letterType} regarding: {$subject}.\n\nProf. Marc-Logan\nCompany Advisor and Shareholder\nParrot Canada Visa Consultant Co. Ltd.";

        if (is_file($pdfAbsPath)) {
            $mail->addAttachment($pdfAbsPath, $pdfFilename);
        }

        $mail->send();
        return ['sent' => true, 'error' => ''];
    } catch (Throwable $e) {
        error_log('[warning_letter] email: ' . $e->getMessage());
        return ['sent' => false, 'error' => $e->getMessage()];
    }
}

/* ============================================================
   UPLOAD PDF TO META MEDIA ENDPOINT — returns media_id or ''
   Most reliable way to attach a document; no need for the file
   to be publicly reachable.
============================================================ */
function pcvc_swl_whatsapp_upload_media(string $phoneId, string $token, string $version, string $pdfAbsPath, string $filename): array
{
    $out = ['id' => '', 'http' => 0, 'body' => ''];
    if (!is_file($pdfAbsPath)) {
        $out['body'] = 'PDF file not found: ' . $pdfAbsPath;
        error_log('[warning_letter] media upload: ' . $out['body']);
        return $out;
    }
    $url = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($phoneId) . '/media';

    $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $filename) ?: 'warning_letter.pdf';
    $cfile = new CURLFile($pdfAbsPath, 'application/pdf', $safeName);
    $fields = [
        'messaging_product' => 'whatsapp',
        'type'              => 'application/pdf',
        'file'              => $cfile,
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token],
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $fields,
    ]);
    $body  = (string) curl_exec($ch);
    $http  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err   = curl_error($ch);
    curl_close($ch);

    $out['http'] = $http;
    $out['body'] = $body !== '' ? $body : $err;
    error_log('[warning_letter] media upload HTTP ' . $http . ' body: ' . $body);

    if ($http >= 200 && $http < 300) {
        $j = json_decode($body, true);
        if (is_array($j) && !empty($j['id'])) {
            $out['id'] = (string) $j['id'];
        }
    }
    return $out;
}

function pcvc_swl_whatsapp_template_lang_codes(string $primary): array
{
    $primary = trim($primary) ?: 'en';
    $codes   = [$primary];
    foreach (['en', 'en_US', 'en_GB'] as $c) {
        if (!in_array($c, $codes, true)) {
            $codes[] = $c;
        }
    }
    return $codes;
}

function pcvc_swl_whatsapp_extract_error_message(array $res): string
{
    $err = xander_whatsapp_extract_error($res['json'] ?? null);
    if ($err) {
        $hint = xander_whatsapp_user_hint($err);
        if ($hint !== '') {
            return $hint;
        }
        return (string) ($err['message'] ?? ('HTTP ' . ($res['http'] ?? 0)));
    }
    return 'HTTP ' . ($res['http'] ?? 0);
}

function pcvc_swl_whatsapp_rejected_template(array $res, array $codes): bool
{
    $http = (int) ($res['http'] ?? 0);
    $error = xander_whatsapp_extract_error($res['json'] ?? null);
    return $http >= 400 && $http < 500
        && !xander_whatsapp_response_has_message_id($res['json'] ?? null)
        && in_array((int) ($error['code'] ?? 0), $codes, true);
}

function pcvc_swl_notice_template_name(): string
{
    $name = trim((string) xander_env_get('WHATSAPP_STAFF_NOTICE_TEMPLATE_NAME'));
    return $name !== '' ? $name : 'pcvc_staff_notice';
}

/**
 * Create the dynamic staff-notice WhatsApp template when it is missing.
 *
 * @return array{ok:bool,status:string,error:string,name:string}
 */
function pcvc_swl_ensure_notice_template(): array
{
    $name = pcvc_swl_notice_template_name();
    $lang = trim((string) xander_env_get('WHATSAPP_STAFF_NOTICE_TEMPLATE_LANG')) ?: 'en';
    $out = ['ok' => false, 'status' => '', 'error' => '', 'name' => $name];

    $token = trim((string) xander_env_get('WHATSAPP_ACCESS_TOKEN'));
    if ($token === '') {
        $token = trim((string) xander_env_get('WHATSAPP_TOKEN'));
    }
    if ($token === '') {
        $token = trim((string) xander_env_get('META_SYSTEM_USER_TOKEN'));
    }
    $waba = trim((string) xander_env_get('WHATSAPP_BUSINESS_ID'));
    if ($token === '' || $waba === '') {
        $out['error'] = 'WhatsApp business id or token is missing.';
        return $out;
    }

    $version = trim((string) xander_env_get('META_GRAPH_VERSION')) ?: 'v21.0';
    $lookup = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($waba)
        . '/message_templates?name=' . rawurlencode($name)
        . '&fields=name,status,language&limit=20';
    $existing = xander_whatsapp_graph_get($lookup, $token);
    if (($existing['http'] ?? 0) >= 200 && ($existing['http'] ?? 0) < 300) {
        $rows = is_array($existing['json']['data'] ?? null) ? $existing['json']['data'] : [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row['name'] ?? '') !== $name) {
                continue;
            }
            $out['ok'] = true;
            $out['status'] = strtoupper(trim((string) ($row['status'] ?? '')));
            return $out;
        }
    }

    $bodyText = "Hello {{1}},\n\n"
        . "This is an official {{2}} regarding: {{3}}.\n\n"
        . "Reference: {{4}}\n\n"
        . "The full letter is attached separately. Please review it carefully and contact the office if you have questions.\n\n"
        . "— Parrot Canada Visa Consultant";

    $payload = [
        'name' => $name,
        'language' => $lang,
        'category' => 'UTILITY',
        'allow_category_change' => true,
        'components' => [[
            'type' => 'BODY',
            'text' => $bodyText,
            'example' => [
                'body_text' => [[
                    'Aline Uwase',
                    'Reminder',
                    'Attendance follow-up',
                    'SL-20261224-12-AB12',
                ]],
            ],
        ]],
    ];

    $createUrl = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($waba) . '/message_templates';
    $res = xander_whatsapp_graph_post($createUrl, $token, $payload);
    $json = is_array($res['json'] ?? null) ? $res['json'] : [];
    if (($res['http'] ?? 0) >= 200 && ($res['http'] ?? 0) < 300) {
        $out['ok'] = true;
        $out['status'] = strtoupper((string) ($json['status'] ?? 'SUBMITTED'));
        return $out;
    }

    $errMsg = (string) (($json['error']['message'] ?? '') ?: ($res['body'] ?? ''));
    if (stripos($errMsg, 'already exists') !== false) {
        $out['ok'] = true;
        $out['status'] = 'EXISTS';
        return $out;
    }
    $out['error'] = $errMsg !== '' ? $errMsg : ('Template creation failed with HTTP ' . (int) ($res['http'] ?? 0));
    return $out;
}

function pcvc_swl_whatsapp_plain_marks(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\u{00A0}", ' ', $text);
    return preg_replace('/\*\*(.+?)\*\*/us', '*$1*', $text) ?? $text;
}

function pcvc_swl_whatsapp_wrap_mark(string $text, string $mark): string
{
    $lines = explode("\n", $text);
    foreach ($lines as &$line) {
        if (trim($line) === '') {
            continue;
        }
        $trimmed = trim($line);
        if (str_starts_with($trimmed, $mark) && str_ends_with($trimmed, $mark) && mb_strlen($trimmed) >= 2) {
            continue;
        }
        $line = preg_replace('/^(\s*)(.*?)(\s*)$/u', '$1' . $mark . '$2' . $mark . '$3', $line) ?? $line;
    }
    unset($line);
    return implode("\n", $lines);
}

function pcvc_swl_whatsapp_walk_node(DOMNode $node): string
{
    if ($node->nodeType === XML_TEXT_NODE) {
        return pcvc_swl_whatsapp_plain_marks((string) $node->textContent);
    }
    if ($node->nodeType !== XML_ELEMENT_NODE) {
        return '';
    }

    $tag = strtolower($node->nodeName);
    if ($tag === 'script' || $tag === 'style') {
        return '';
    }
    if ($tag === 'br') {
        return "\n";
    }

    $inner = '';
    foreach ($node->childNodes as $child) {
        $inner .= pcvc_swl_whatsapp_walk_node($child);
    }

    if ($tag === 'strong' || $tag === 'b') {
        return pcvc_swl_whatsapp_wrap_mark($inner, '*');
    }
    if ($tag === 'em' || $tag === 'i') {
        return pcvc_swl_whatsapp_wrap_mark($inner, '_');
    }
    if ($tag === 'li') {
        $inner = trim($inner);
        if ($inner !== '' && !preg_match('/^(?:[•\-\*]|🔴)/u', $inner)) {
            $inner = '• ' . $inner;
        }
        return $inner . "\n";
    }
    if (in_array($tag, ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'tr', 'blockquote', 'section'], true)) {
        return rtrim($inner) . "\n\n";
    }
    if (in_array($tag, ['ul', 'ol', 'table', 'tbody'], true)) {
        return rtrim($inner) . "\n";
    }
    return $inner;
}

/** Convert the editor HTML into WhatsApp text, keeping line breaks and bold. */
function pcvc_swl_html_to_whatsapp(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $dom = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $loaded = $dom->loadHTML('<?xml encoding="UTF-8"><html><body><div id="swl-root">' . $html . '</div></body></html>');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $text = '';
    if ($loaded) {
        $root = null;
        foreach ($dom->getElementsByTagName('div') as $div) {
            if ($div instanceof DOMElement && $div->getAttribute('id') === 'swl-root') {
                $root = $div;
                break;
            }
        }
        if ($root) {
            $text = pcvc_swl_whatsapp_walk_node($root);
        }
    }
    if (trim($text) === '') {
        $fallback = str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'], "\n", $html);
        $text = pcvc_swl_whatsapp_plain_marks(html_entity_decode(strip_tags($fallback), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    return trim($text);
}

function pcvc_swl_whatsapp_response_ok(array $res): bool
{
    return ($res['http'] ?? 0) >= 200
        && ($res['http'] ?? 0) < 300
        && xander_whatsapp_response_has_message_id($res['json'] ?? null);
}

function pcvc_swl_whatsapp_is_not_registered(array $res): bool
{
    $err = xander_whatsapp_extract_error($res['json'] ?? null);
    $code = (int) ($err['code'] ?? 0);
    $sub = (int) ($err['subcode'] ?? 0);
    return in_array($code, [131026, 131045, 131051], true)
        || in_array($sub, [131026, 131045, 131051], true);
}

function pcvc_swl_letter_lines_template_name(): string
{
    $name = trim((string) xander_env_get('WHATSAPP_STAFF_LETTER_LINES_TEMPLATE_NAME'));
    return $name !== '' ? $name : 'pcvc_staff_letter_lines';
}

function pcvc_swl_letter_lines_template_body(): string
{
    return "This is a staff letter from Parrot Canada Visa Consultant management. Please read the full message below and follow every instruction.\n\n"
        . "{{1}}\n{{2}}\n{{3}}\n{{4}}\n{{5}}\n{{6}}\n\n"
        . "Parrot Canada Visa Consultant";
}

function pcvc_swl_letter_lines_blank(): string
{
    return "\u{00A0}";
}

/** Return the six template parameters if the complete letter fits. */
function pcvc_swl_whatsapp_letter_lines(string $contentHtml): ?array
{
    $text = pcvc_swl_html_to_whatsapp($contentHtml);
    $lines = explode("\n", $text);
    if ($text === '' || count($lines) > 6) {
        return null;
    }

    foreach ($lines as &$line) {
        $line = trim($line);
        if (mb_strlen($line) > 700 || str_contains($line, "\t") || str_contains($line, '     ')) {
            return null;
        }
        if ($line === '') {
            $line = pcvc_swl_letter_lines_blank();
        }
    }
    unset($line);

    $lines = array_pad($lines, 6, pcvc_swl_letter_lines_blank());
    $vars = array_combine(['{{1}}', '{{2}}', '{{3}}', '{{4}}', '{{5}}', '{{6}}'], $lines);
    return mb_strlen(strtr(pcvc_swl_letter_lines_template_body(), $vars)) <= 1000 ? $lines : null;
}

/**
 * @param list<string> $lines
 * @return array{sent:bool,error:string,detail:string,not_on_whatsapp:bool,rejected_template:bool}
 */
function pcvc_swl_whatsapp_send_letter_lines(
    string $to,
    string $url,
    string $token,
    array $lines,
    string $tplName,
    string $tplLang
): array {
    $params = array_map(static fn(string $line): array => ['type' => 'text', 'text' => $line], $lines);

    $last = ['sent' => false, 'error' => 'WhatsApp letter text failed.', 'detail' => '', 'not_on_whatsapp' => false, 'rejected_template' => false];
    foreach (pcvc_swl_whatsapp_template_lang_codes($tplLang) as $lang) {
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $to,
            'type'              => 'template',
            'template'          => [
                'name'       => $tplName,
                'language'   => ['code' => $lang],
                'components' => [['type' => 'body', 'parameters' => $params]],
            ],
        ];
        $res = xander_whatsapp_graph_post($url, $token, $payload);
        $last['detail'] = substr((string) ($res['body'] ?? ''), 0, 500);
        if (pcvc_swl_whatsapp_response_ok($res)) {
            $last['sent'] = true;
            $last['error'] = '';
            $last['rejected_template'] = false;
            return $last;
        }
        if (pcvc_swl_whatsapp_is_not_registered($res)) {
            $last['error'] = pcvc_swl_whatsapp_extract_error_message($res);
            $last['not_on_whatsapp'] = true;
            $last['rejected_template'] = false;
            return $last;
        }
        $last['error'] = pcvc_swl_whatsapp_extract_error_message($res);
        $last['rejected_template'] = pcvc_swl_whatsapp_rejected_template($res, [132000, 132001, 132005, 132012, 132015, 132016]);
        if (!pcvc_swl_whatsapp_rejected_template($res, [132001])) {
            break;
        }
    }
    return $last;
}

/**
 * Attach the full letter to one approved document-header template message.
 *
 * @return array{sent:bool,method:string,error:string,not_on_whatsapp:bool,pdf_attached:bool,detail:string}
 */
function pcvc_swl_whatsapp_deliver_pdf(
    string $to,
    string $url,
    string $token,
    string $tplName,
    string $tplLang,
    array $bodyParams,
    string $mediaId,
    string $docFilename,
    string $pdfPublicUrl
): array {
    $result = [
        'sent' => false, 'method' => '', 'error' => '', 'not_on_whatsapp' => false,
        'pdf_attached' => false, 'detail' => '',
    ];
    $pdfHttps = preg_match('#^https://#i', $pdfPublicUrl) === 1;
    if ($mediaId === '' && !$pdfHttps) {
        $result['error'] = 'The letter PDF could not be uploaded to WhatsApp.';
        return $result;
    }

    $document = $mediaId !== ''
        ? ['id' => $mediaId, 'filename' => $docFilename]
        : ['link' => $pdfPublicUrl, 'filename' => $docFilename];

    $lastErr = '';
    foreach (pcvc_swl_whatsapp_template_lang_codes($tplLang) as $lang) {
        $components = [
            [
                'type' => 'header',
                'parameters' => [[
                    'type' => 'document',
                    'document' => $document,
                ]],
            ],
            ['type' => 'body', 'parameters' => $bodyParams],
        ];
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $to,
            'type'              => 'template',
            'template'          => [
                'name'       => $tplName,
                'language'   => ['code' => $lang],
                'components' => $components,
            ],
        ];
        $res = xander_whatsapp_graph_post($url, $token, $payload);
        $result['detail'] = substr((string) ($res['body'] ?? ''), 0, 500);

        if (pcvc_swl_whatsapp_response_ok($res)) {
            $result['sent'] = true;
            $result['pdf_attached'] = true;
            $result['method'] = $mediaId !== '' ? 'template_with_pdf_header' : 'template_with_pdf_header_link';
            return $result;
        }
        if (pcvc_swl_whatsapp_is_not_registered($res)) {
            $result['error'] = 'This number is not on WhatsApp — message not delivered.';
            $result['not_on_whatsapp'] = true;
            return $result;
        }
        $lastErr = pcvc_swl_whatsapp_extract_error_message($res);

        if ($mediaId !== '' && $pdfHttps && pcvc_swl_whatsapp_rejected_template($res, [132012])) {
            $linkPayload = $payload;
            $linkPayload['template']['components'][0]['parameters'][0]['document'] = [
                'link' => $pdfPublicUrl,
                'filename' => $docFilename,
            ];
            $linkRes = xander_whatsapp_graph_post($url, $token, $linkPayload);
            $result['detail'] = substr((string) ($linkRes['body'] ?? ''), 0, 500);
            if (pcvc_swl_whatsapp_response_ok($linkRes)) {
                $result['sent'] = true;
                $result['pdf_attached'] = true;
                $result['method'] = 'template_with_pdf_header_link';
                return $result;
            }
            $lastErr = pcvc_swl_whatsapp_extract_error_message($linkRes);
            $res = $linkRes;
        }

        if (!pcvc_swl_whatsapp_rejected_template($res, [132001])) {
            break;
        }
    }

    $result['error'] = 'WhatsApp letter PDF failed: ' . ($lastErr ?: 'unknown error');
    return $result;
}

function pcvc_swl_send_whatsapp(
    string $phoneRaw,
    string $staffName,
    string $subject,
    string $pdfPublicUrl,
    string $referenceCode,
    string $pdfAbsPath = '',
    string $letterType = 'Warning letter',
    string $contentHtml = ''
): array {
    $token   = trim((string) xander_env_get('WHATSAPP_ACCESS_TOKEN'));
    if ($token === '') $token = trim((string) xander_env_get('WHATSAPP_TOKEN'));
    if ($token === '') $token = trim((string) xander_env_get('META_SYSTEM_USER_TOKEN'));
    $phoneId = trim((string) xander_env_get('WHATSAPP_PHONE_NUMBER_ID'));

    $result = ['sent' => false, 'method' => '', 'error' => '', 'not_on_whatsapp' => false, 'cc' => ['sent' => false, 'error' => '', 'to' => '']];
    if ($token === '' || $phoneId === '') {
        $result['error'] = 'WhatsApp is not configured (token/phone-id missing).';
        return $result;
    }

    // Fail fast with a clear message when Meta has invalidated the token (OAuth 190/460).
    $probeVersion = trim((string) xander_env_get('META_GRAPH_VERSION')) ?: 'v19.0';
    $probeUrl = 'https://graph.facebook.com/' . rawurlencode($probeVersion) . '/' . rawurlencode($phoneId)
        . '?fields=display_phone_number';
    $probe = xander_whatsapp_graph_get($probeUrl, $token);
    if (($probe['http'] ?? 0) === 401 || (int) (($probe['json']['error']['code'] ?? 0) === 190)) {
        $err = xander_whatsapp_extract_error($probe['json'] ?? null) ?: [
            'code' => 190,
            'subcode' => (int) ($probe['json']['error']['error_subcode'] ?? 0),
            'message' => (string) ($probe['json']['error']['message'] ?? 'Authentication Error'),
        ];
        $result['error'] = xander_whatsapp_user_hint($err);
        $result['detail'] = substr((string) ($probe['body'] ?? ''), 0, 500);
        return $result;
    }

    $dcc       = trim((string) xander_env_get('WHATSAPP_DEFAULT_COUNTRY_CODE'));
    $defaultCc = $dcc !== '' ? $dcc : null;
    $to        = xander_format_phone_for_whatsapp_e164($phoneRaw, $defaultCc);
    if ($to === null || $to === '') {
        $result['error'] = 'Staff phone number is missing or invalid.';
        return $result;
    }

    $version = trim((string) xander_env_get('META_GRAPH_VERSION')) ?: 'v19.0';
    $url     = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($phoneId) . '/messages';

    $letterType = pcvc_swl_normalize_letter_type($letterType);
    $isWarning = strcasecmp($letterType, 'Warning letter') === 0;
    if (!$isWarning && ($lines = pcvc_swl_whatsapp_letter_lines($contentHtml)) !== null) {
        $text = pcvc_swl_whatsapp_send_letter_lines(
            $to, $url, $token, $lines, pcvc_swl_letter_lines_template_name(),
            trim((string) xander_env_get('WHATSAPP_STAFF_LETTER_LINES_TEMPLATE_LANG')) ?: 'en'
        );
        // Switch templates only when Meta explicitly rejected the text request.
        if ($text['sent'] || !$text['rejected_template']) {
            return array_replace($result, [
                'sent' => $text['sent'],
                'method' => $text['sent'] ? 'letter_text_template' : '',
                'error' => $text['error'],
                'not_on_whatsapp' => $text['not_on_whatsapp'],
                'pdf_attached' => false,
                'detail' => $text['detail'],
            ]);
        }
    }

    if ($isWarning) {
        $tplName = trim((string) xander_env_get('WHATSAPP_WARNING_LETTER_TEMPLATE_NAME')) ?: 'pcvc_warning_letter';
        $tplLang = trim((string) xander_env_get('WHATSAPP_WARNING_LETTER_TEMPLATE_LANG')) ?: 'en';
    } else {
        $tplName = trim((string) xander_env_get('WHATSAPP_STAFF_LETTER_PDF_TEMPLATE_NAME')) ?: 'pcvc_document_share';
        $tplLang = trim((string) xander_env_get('WHATSAPP_STAFF_LETTER_PDF_TEMPLATE_LANG')) ?: 'en';
    }
    $safeType = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $letterType) ?: 'Staff_Letter';
    $docFilename = $safeType . '_' . $referenceCode . '.pdf';

    $mediaId = '';
    if ($pdfAbsPath !== '' && is_file($pdfAbsPath)) {
        for ($try = 0; $try < 2 && $mediaId === ''; $try++) {
            $upload = pcvc_swl_whatsapp_upload_media($phoneId, $token, $version, $pdfAbsPath, $docFilename);
            if ($upload['id'] !== '') {
                $mediaId = $upload['id'];
            } else {
                error_log('[warning_letter] PDF upload to Meta failed (try ' . ($try + 1) . ', HTTP ' . $upload['http'] . ').');
                if ($try === 0) {
                    usleep(300000);
                }
            }
        }
    } else {
        error_log('[warning_letter] PDF file missing at: ' . $pdfAbsPath);
    }

    $bodyParams = $isWarning
        ? [
            ['type' => 'text', 'text' => pcvc_brochure_wa_sanitize_param($staffName ?: 'Colleague')],
            ['type' => 'text', 'text' => pcvc_brochure_wa_sanitize_param($subject)],
            ['type' => 'text', 'text' => pcvc_brochure_wa_sanitize_param($referenceCode)],
        ]
        : [
            ['type' => 'text', 'text' => pcvc_brochure_wa_sanitize_param($staffName ?: 'Colleague')],
        ];

    $primary = pcvc_swl_whatsapp_deliver_pdf(
        $to, $url, $token, $tplName, $tplLang, $bodyParams, $mediaId, $docFilename, $pdfPublicUrl
    );
    $result['sent']             = !empty($primary['sent']);
    $result['method']           = (string) ($primary['method'] ?? '');
    $result['error']            = (string) ($primary['error'] ?? '');
    $result['not_on_whatsapp']  = !empty($primary['not_on_whatsapp']);
    $result['pdf_attached']     = !empty($primary['pdf_attached']);
    $result['detail']           = (string) ($primary['detail'] ?? '');

    return $result;
}

/* ============================================================
   PERSIST RECORD
============================================================ */
function pcvc_swl_save_record(mysqli $conn, array $r): int
{
    pcvc_swl_ensure_schema($conn);
    $stmt = $conn->prepare("
        INSERT INTO staff_warning_letters
            (staff_id, staff_name, staff_email, staff_phone,
             subject, letter_type, content_html, pdf_path,
             email_sent, email_error, whatsapp_sent, whatsapp_method, whatsapp_error,
             created_by, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?, NOW())
    ");
    if (!$stmt) return 0;
    $staffId   = (int) $r['staff_id'];
    $staffName = (string) ($r['staff_name'] ?? '');
    $staffMail = (string) ($r['staff_email'] ?? '');
    $staffPhone= (string) ($r['staff_phone'] ?? '');
    $subj      = (string) ($r['subject'] ?? '');
    $letterType = pcvc_swl_normalize_letter_type((string) ($r['letter_type'] ?? ''));
    $html      = (string) ($r['content_html'] ?? '');
    $pdfPath   = (string) ($r['pdf_path'] ?? '');
    $emSent    = !empty($r['email_sent']) ? 1 : 0;
    $emErr     = (string) ($r['email_error'] ?? '');
    $waSent    = !empty($r['whatsapp_sent']) ? 1 : 0;
    $waMethod  = (string) ($r['whatsapp_method'] ?? '');
    $waErr     = (string) ($r['whatsapp_error'] ?? '');
    $createdBy = (int) ($r['created_by'] ?? 0);

    $stmt->bind_param(
        'isssssssisissi',
        $staffId, $staffName, $staffMail, $staffPhone,
        $subj, $letterType, $html, $pdfPath,
        $emSent, $emErr, $waSent, $waMethod, $waErr,
        $createdBy
    );
    $stmt->execute();
    $id = (int) $conn->insert_id;
    $stmt->close();
    return $id;
}

/* ============================================================
   REFERENCE CODE
============================================================ */
function pcvc_swl_make_reference(int $staffId): string
{
    return 'SL-' . date('Ymd') . '-' . $staffId . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
}
