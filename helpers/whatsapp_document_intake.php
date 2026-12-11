<?php
declare(strict_types=1);

/**
 * WhatsApp Attachment Intake — match student by phone/email, classify document
 * using cPanel's Gemini API key, and attach directly to student_applications
 * and/or self_registrations.
 */

require_once __DIR__ . '/env_load.php';
require_once __DIR__ . '/application_documents_admin.php';
require_once __DIR__ . '/document_vision_gemini.php';
require_once __DIR__ . '/self_registration.php';

function pcvc_wa_intake_expected_token(): string
{
    $tok = trim(xander_env_get('MIS_WHATSAPP_INTAKE_TOKEN'));
    if ($tok !== '') {
        return $tok;
    }
    $fallbackSeed = trim(xander_env_get('WHATSAPP_ACCESS_TOKEN'));
    if ($fallbackSeed !== '') {
        return hash_hmac('sha256', 'pcvc_wa_doc_intake_v1', $fallbackSeed);
    }
    return '';
}

function pcvc_wa_intake_ensure_log_table(mysqli $conn): void
{
    @$conn->query(
        "CREATE TABLE IF NOT EXISTS `whatsapp_document_intake_log` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `source_message_id` VARCHAR(191) NOT NULL DEFAULT '',
            `phone` VARCHAR(64) NOT NULL DEFAULT '',
            `email` VARCHAR(191) NOT NULL DEFAULT '',
            `student_application_id` INT NULL DEFAULT NULL,
            `self_registration_id` INT UNSIGNED NULL DEFAULT NULL,
            `original_filename` VARCHAR(255) NOT NULL DEFAULT '',
            `mime_type` VARCHAR(120) NOT NULL DEFAULT '',
            `doc_key` VARCHAR(64) NOT NULL DEFAULT '',
            `confidence` DECIMAL(4,3) NOT NULL DEFAULT 0.000,
            `reason` VARCHAR(500) NOT NULL DEFAULT '',
            `saved_path` VARCHAR(500) NOT NULL DEFAULT '',
            `status` VARCHAR(40) NOT NULL DEFAULT 'received',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_wa_intake_msg` (`source_message_id`),
            KEY `idx_wa_intake_app` (`student_application_id`),
            KEY `idx_wa_intake_phone` (`phone`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function pcvc_wa_intake_digits(string $phone): string
{
    return preg_replace('/\D+/', '', $phone) ?? '';
}

function pcvc_wa_intake_phone_matches(string $a, string $b): bool
{
    $da = pcvc_wa_intake_digits($a);
    $db = pcvc_wa_intake_digits($b);
    if ($da === '' || $db === '') {
        return false;
    }
    if ($da === $db) {
        return true;
    }
    $la = strlen($da) >= 9 ? substr($da, -9) : $da;
    $lb = strlen($db) >= 9 ? substr($db, -9) : $db;
    return strlen($la) >= 8 && $la === $lb;
}

/**
 * Locate the best matching student_applications and/or self_registrations row.
 *
 * @return array{app:?array,self_reg:?array,student_name:string,student_email:string}
 */
function pcvc_wa_intake_find_student(mysqli $conn, string $phone, string $email = ''): array
{
    $digits = pcvc_wa_intake_digits($phone);
    $last9 = strlen($digits) >= 9 ? substr($digits, -9) : $digits;
    $emailNorm = strtolower(trim($email));

    $appRow = null;
    $selfRegRow = null;

    // 1) Search student_applications
    $candidates = [];
    if ($last9 !== '' && strlen($last9) >= 7) {
        $like = '%' . $last9;
        $sql = "SELECT * FROM student_applications
                WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CONCAT(COALESCE(area_code,''), COALESCE(phone_number,'')), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
                   OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone_number,''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
                ORDER BY id DESC LIMIT 10";
        $st = $conn->prepare($sql);
        if ($st) {
            $st->bind_param('ss', $like, $like);
            $st->execute();
            $res = $st->get_result();
            while ($r = $res->fetch_assoc()) {
                $candidates[(int) $r['id']] = $r;
            }
            $st->close();
        }
    }
    if ($emailNorm !== '') {
        $st = $conn->prepare("SELECT * FROM student_applications WHERE LOWER(TRIM(COALESCE(email,''))) = ? ORDER BY id DESC LIMIT 10");
        if ($st) {
            $st->bind_param('s', $emailNorm);
            $st->execute();
            $res = $st->get_result();
            while ($r = $res->fetch_assoc()) {
                $candidates[(int) $r['id']] = $r;
            }
            $st->close();
        }
    }

    if ($candidates) {
        // Prefer latest application that still has at least one missing document
        krsort($candidates);
        foreach ($candidates as $cand) {
            $missing = pcvc_wa_intake_missing_app_keys($cand);
            if (!empty($missing)) {
                $appRow = $cand;
                break;
            }
        }
        if (!$appRow) {
            $appRow = reset($candidates);
        }
    }

    // 2) Search self_registrations
    pcvc_self_reg_ensure_schema($conn);
    if ($appRow && !empty($appRow['self_registration_id'])) {
        $srId = (int) $appRow['self_registration_id'];
        $st = $conn->prepare("SELECT * FROM self_registrations WHERE id = ? LIMIT 1");
        if ($st) {
            $st->bind_param('i', $srId);
            $st->execute();
            $selfRegRow = $st->get_result()->fetch_assoc() ?: null;
            $st->close();
        }
    }

    if (!$selfRegRow) {
        $srCandidates = [];
        if ($last9 !== '' && strlen($last9) >= 7) {
            $like = '%' . $last9;
            $st = $conn->prepare(
                "SELECT * FROM self_registrations
                 WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone,''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
                 ORDER BY id DESC LIMIT 10"
            );
            if ($st) {
                $st->bind_param('s', $like);
                $st->execute();
                $res = $st->get_result();
                while ($r = $res->fetch_assoc()) {
                    $srCandidates[(int) $r['id']] = $r;
                }
                $st->close();
            }
        }
        if ($emailNorm !== '') {
            $st = $conn->prepare("SELECT * FROM self_registrations WHERE LOWER(TRIM(COALESCE(email,''))) = ? ORDER BY id DESC LIMIT 10");
            if ($st) {
                $st->bind_param('s', $emailNorm);
                $st->execute();
                $res = $st->get_result();
                while ($r = $res->fetch_assoc()) {
                    $srCandidates[(int) $r['id']] = $r;
                }
                $st->close();
            }
        }
        if ($srCandidates) {
            krsort($srCandidates);
            $selfRegRow = reset($srCandidates);
        }
    }

    // If we found self_registrations with a linked student_application_id, load that appRow too
    if (!$appRow && $selfRegRow && !empty($selfRegRow['student_application_id'])) {
        $saId = (int) $selfRegRow['student_application_id'];
        $st = $conn->prepare("SELECT * FROM student_applications WHERE id = ? LIMIT 1");
        if ($st) {
            $st->bind_param('i', $saId);
            $st->execute();
            $appRow = $st->get_result()->fetch_assoc() ?: null;
            $st->close();
        }
    }

    $name = '';
    $studentEmail = '';
    if ($appRow) {
        $name = trim((string) ($appRow['first_name'] ?? '') . ' ' . (string) ($appRow['last_name'] ?? ''));
        $studentEmail = trim((string) ($appRow['email'] ?? ''));
    }
    if ($name === '' && $selfRegRow) {
        $name = trim((string) ($selfRegRow['full_name'] ?? ''));
    }
    if ($studentEmail === '' && $selfRegRow) {
        $studentEmail = trim((string) ($selfRegRow['email'] ?? ''));
    }

    return [
        'app' => $appRow,
        'self_reg' => $selfRegRow,
        'student_name' => $name,
        'student_email' => $studentEmail,
    ];
}

/** @return array<int,string> */
function pcvc_wa_intake_missing_app_keys(array $appRow): array
{
    $missing = [];
    foreach (pcvc_app_document_types() as $key => $def) {
        $col = $def['column'];
        if (!pcvc_app_document_has_value($appRow[$col] ?? null, (bool) $def['multiple'])) {
            $missing[] = $key;
        }
    }
    return $missing;
}

/** @return array<string,string> Map application doc_key -> self_registration doc_key */
function pcvc_wa_intake_self_reg_slot_map(): array
{
    return [
        'payment_proof'       => 'payment_proof',
        'passport'            => 'passport',
        'high_school_degree'  => 'diplomas',
        'degree_transcripts'  => 'transcripts',
        'cv_resume'           => 'cv',
        'birth_certificate'   => 'birth_certificate',
        'english_certificate' => 'language_certificate',
    ];
}

/** Extract plain text from a .docx file when needed for Gemini classification. */
function pcvc_wa_intake_extract_docx_text(string $path): string
{
    if (!class_exists('ZipArchive')) {
        return '';
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return '';
    }
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if (!is_string($xml) || $xml === '') {
        return '';
    }
    $text = strip_tags(str_replace(['</w:p>', '</w:tr>'], "\n", $xml));
    return trim(preg_replace('/\s+/', ' ', $text) ?? '');
}

/**
 * Classify a student attachment using cPanel's Gemini API key.
 *
 * @param array<int,string> $missingKeys
 * @return array{ok:bool,doc_key:string,confidence:float,reason:string,error?:string}
 */
function pcvc_wa_intake_classify_with_gemini(
    string $absPath,
    string $mimeType,
    string $origFilename,
    string $caption,
    array $missingKeys
): array {
    if (!pcvc_docvision_is_configured()) {
        return ['ok' => false, 'doc_key' => 'unknown', 'confidence' => 0.0, 'reason' => '', 'error' => 'GEMINI_API_KEY not configured on cPanel'];
    }

    $validKeys = array_keys(pcvc_app_document_types());
    $missingText = $missingKeys ? implode(', ', $missingKeys) : 'none specified';

    $prompt = "You are a document classifier for Parrot Canada Visa Consultant (student admissions & visa MIS).\n"
        . "Inspect the attached student file (and filename/caption context) and classify it into EXACTLY ONE of these keys:\n"
        . "- passport: Passport biodata page or travel passport document\n"
        . "- high_school_degree: High school diploma, secondary school certificate, A2/S6/KCSE/WAEC/Baccalaureate/degree certificate\n"
        . "- degree_transcripts: Academic transcripts, school report cards, grade sheets, university transcripts, releve de notes\n"
        . "- cv_resume: Curriculum Vitae (CV) or Resume\n"
        . "- personal_statement: Personal Statement, Statement of Purpose (SOP), Motivation Letter, Study Plan\n"
        . "- recommendation_letters: Recommendation Letter or Reference Letter\n"
        . "- english_certificate: English or French language proficiency certificate (IELTS, TOEFL, Duolingo, TEF, TCF, Medium of Instruction letter)\n"
        . "- birth_certificate: Birth Certificate or Acte de naissance\n"
        . "- payment_proof: Payment receipt, bank transfer slip, mobile money payment screenshot, invoice payment proof\n"
        . "- unknown: Not one of the above documents (e.g. random photo, selfie, chat screenshot without payment/document)\n\n"
        . "Context:\n"
        . "- Original filename: " . ($origFilename !== '' ? $origFilename : 'unknown') . "\n"
        . "- Student WhatsApp caption: " . ($caption !== '' ? $caption : '(none)') . "\n"
        . "- Currently missing documents for this student: {$missingText}\n\n"
        . "Return ONLY valid JSON with keys: {\"doc_key\": \"...\", \"confidence\": 0.0-1.0, \"reason\": \"brief 1-sentence explanation\"}.";

    $parts = [['text' => $prompt]];

    $mimeLower = strtolower(trim($mimeType));
    $ext = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));
    $inlineMimes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'application/pdf'];

    if ($mimeLower === 'image/jpg') {
        $mimeLower = 'image/jpeg';
    }
    if (!in_array($mimeLower, $inlineMimes, true)) {
        if ($ext === 'pdf') {
            $mimeLower = 'application/pdf';
        } elseif (in_array($ext, ['jpg', 'jpeg'], true)) {
            $mimeLower = 'image/jpeg';
        } elseif ($ext === 'png') {
            $mimeLower = 'image/png';
        } elseif ($ext === 'webp') {
            $mimeLower = 'image/webp';
        }
    }

    if (in_array($mimeLower, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
        $bytes = @file_get_contents($absPath);
        if ($bytes === false || $bytes === '') {
            return ['ok' => false, 'doc_key' => 'unknown', 'confidence' => 0.0, 'reason' => '', 'error' => 'Could not read file bytes'];
        }
        $parts[] = [
            'inline_data' => [
                'mime_type' => $mimeLower,
                'data' => base64_encode($bytes),
            ],
        ];
    } elseif ($ext === 'docx' || str_contains($mimeLower, 'wordprocessingml')) {
        $docText = pcvc_wa_intake_extract_docx_text($absPath);
        if ($docText !== '') {
            $parts[] = ['text' => "Extracted document text (first 6000 chars):\n" . substr($docText, 0, 6000)];
        }
    } else {
        // Fallback: try pdf text if readable
        $parts[] = ['text' => 'Binary file cannot be rendered inline; rely on filename and caption.'];
    }

    $payload = [
        'contents' => [
            ['role' => 'user', 'parts' => $parts],
        ],
        'generationConfig' => [
            'temperature' => 0.1,
            'maxOutputTokens' => 256,
            'responseMimeType' => 'application/json',
        ],
    ];

    $ch = curl_init(pcvc_docvision_endpoint());
    curl_setopt_array($ch, pcvc_docvision_curl_options(60) + [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $raw = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if (!is_string($raw) || $http < 200 || $http >= 300) {
        return [
            'ok' => false,
            'doc_key' => 'unknown',
            'confidence' => 0.0,
            'reason' => '',
            'error' => 'Gemini HTTP ' . $http . ($curlErr !== '' ? ': ' . $curlErr : ''),
        ];
    }

    $json = json_decode($raw, true);
    $text = (string) ($json['candidates'][0]['content']['parts'][0]['text'] ?? '');
    $text = trim($text);
    if (str_starts_with($text, '```')) {
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/s', '', $text) ?? $text;
    }
    $parsed = json_decode(trim($text), true);
    if (!is_array($parsed)) {
        return ['ok' => false, 'doc_key' => 'unknown', 'confidence' => 0.0, 'reason' => '', 'error' => 'Invalid JSON from Gemini'];
    }

    $docKey = strtolower(trim((string) ($parsed['doc_key'] ?? 'unknown')));
    if ($docKey !== 'unknown' && !in_array($docKey, $validKeys, true)) {
        $docKey = 'unknown';
    }
    $conf = (float) ($parsed['confidence'] ?? 0.0);
    if ($conf < 0.0) {
        $conf = 0.0;
    } elseif ($conf > 1.0) {
        $conf = 1.0;
    }
    $reason = trim((string) ($parsed['reason'] ?? ''));

    return [
        'ok' => true,
        'doc_key' => $docKey,
        'confidence' => $conf,
        'reason' => $reason,
    ];
}

/**
 * Save a classified file to student_applications and/or self_registrations.
 *
 * @return array{ok:bool,saved_path:string,saved_self_reg_path:string,remaining_missing:array<int,string>,error?:string}
 */
function pcvc_wa_intake_save_document(
    mysqli $conn,
    ?array $appRow,
    ?array $selfRegRow,
    string $docKey,
    string $absTmpPath,
    string $origFilename,
    string $mimeType
): array {
    $def = pcvc_app_document_type($docKey);
    if (!$def) {
        return ['ok' => false, 'saved_path' => '', 'saved_self_reg_path' => '', 'remaining_missing' => [], 'error' => 'Unknown document type'];
    }

    $ext = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));
    if ($ext === '') {
        $ext = match (strtolower($mimeType)) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/msword' => 'doc',
            default => 'jpg',
        };
    }
    $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx'];
    if (!in_array($ext, $allowed, true)) {
        return ['ok' => false, 'saved_path' => '', 'saved_self_reg_path' => '', 'remaining_missing' => [], 'error' => 'Unsupported file extension: ' . $ext];
    }

    $safeBase = preg_replace('/[^a-zA-Z0-9._-]+/', '_', pathinfo($origFilename, PATHINFO_FILENAME)) ?: 'whatsapp_doc';
    $savedAppPath = '';
    $savedSelfRegPath = '';
    $remainingLabels = [];

    // 1) Save to student_applications
    if ($appRow && !empty($appRow['id'])) {
        $appId = (int) $appRow['id'];
        $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }
        $filename = time() . '_' . $appId . '_' . $docKey . '_wa_' . $safeBase . '.' . $ext;
        $destAbs = $uploadDir . DIRECTORY_SEPARATOR . $filename;
        if (!@copy($absTmpPath, $destAbs)) {
            return ['ok' => false, 'saved_path' => '', 'saved_self_reg_path' => '', 'remaining_missing' => [], 'error' => 'Failed to save file into uploads/'];
        }
        $savedAppPath = 'uploads/' . $filename;

        $col = $def['column'];
        if ($def['multiple']) {
            $existing = [];
            $rawCol = $appRow[$col] ?? null;
            if (is_string($rawCol) && $rawCol !== '') {
                $decoded = json_decode($rawCol, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $p) {
                        if (is_string($p) && trim($p) !== '') {
                            $existing[] = $p;
                        }
                    }
                }
            }
            $existing[] = $savedAppPath;
            $val = json_encode(array_values(array_unique($existing)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $val = $savedAppPath;
        }

        $sql = "UPDATE student_applications SET `{$col}` = ? WHERE id = ? LIMIT 1";
        $u = $conn->prepare($sql);
        if (!$u || !$u->bind_param('si', $val, $appId) || !$u->execute()) {
            @unlink($destAbs);
            return ['ok' => false, 'saved_path' => '', 'saved_self_reg_path' => '', 'remaining_missing' => [], 'error' => 'Database update failed for student_applications'];
        }
        $u->close();

        // Reload to compute remaining missing documents
        $st2 = $conn->prepare('SELECT * FROM student_applications WHERE id = ? LIMIT 1');
        if ($st2) {
            $st2->bind_param('i', $appId);
            $st2->execute();
            $fresh = $st2->get_result()->fetch_assoc();
            $st2->close();
            if ($fresh) {
                $types = pcvc_app_document_types();
                foreach (pcvc_wa_intake_missing_app_keys($fresh) as $mk) {
                    if (isset($types[$mk])) {
                        $remainingLabels[] = $types[$mk]['label'];
                    }
                }
            }
        }
    }

    // 2) Also save to self_registration_documents if matching self_registrations row exists
    $slotMap = pcvc_wa_intake_self_reg_slot_map();
    if ($selfRegRow && !empty($selfRegRow['id']) && !empty($selfRegRow['token']) && isset($slotMap[$docKey])) {
        $regId = (int) $selfRegRow['id'];
        $srToken = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $selfRegRow['token']);
        $srKey = $slotMap[$docKey];
        if ($srToken !== '') {
            $srDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'self_registration' . DIRECTORY_SEPARATOR . $srToken;
            if (!is_dir($srDir)) {
                @mkdir($srDir, 0755, true);
            }
            $storedName = $srKey . '_wa_' . time() . '_' . $safeBase . '.' . $ext;
            $srDest = $srDir . DIRECTORY_SEPARATOR . $storedName;
            if (@copy($absTmpPath, $srDest)) {
                $sizeBytes = (int) (@filesize($srDest) ?: 0);
                $stDoc = $conn->prepare(
                    "INSERT INTO self_registration_documents (registration_id, doc_key, original_name, stored_name, mime, size_bytes, uploaded_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE
                       original_name = VALUES(original_name),
                       stored_name = VALUES(stored_name),
                       mime = VALUES(mime),
                       size_bytes = VALUES(size_bytes),
                       uploaded_at = NOW()"
                );
                if ($stDoc) {
                    $stDoc->bind_param('issssi', $regId, $srKey, $origFilename, $storedName, $mimeType, $sizeBytes);
                    $stDoc->execute();
                    $stDoc->close();
                    $savedSelfRegPath = 'uploads/self_registration/' . $srToken . '/' . $storedName;
                }
            }
        }
    }

    return [
        'ok' => ($savedAppPath !== '' || $savedSelfRegPath !== ''),
        'saved_path' => $savedAppPath !== '' ? $savedAppPath : $savedSelfRegPath,
        'saved_self_reg_path' => $savedSelfRegPath,
        'remaining_missing' => $remainingLabels,
    ];
}
