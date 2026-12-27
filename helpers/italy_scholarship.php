<?php
declare(strict_types=1);

require_once __DIR__ . '/edu_mandate_review.php';

const ITALY_SCHOLARSHIP_TITLE = 'ITALIAN FULL FUNDED SCHOLARSHIP 2027';
const ITALY_SCHOLARSHIP_FIELDS = [
    'full_name' => ['Full name', 'text', 180, 'name'],
    'birth_date' => ['Date of birth', 'date', 10, 'bday'],
    'nationality' => ['Nationality', 'text', 100, 'country-name'],
    'email' => ['Email address', 'email', 254, 'email'],
    'phone' => ['Phone / WhatsApp', 'tel', 42, 'tel'],
    'qualification' => ['Highest qualification', 'text', 180, 'off'],
    'previous_field' => ['Previous field of study', 'text', 180, 'off'],
];
const ITALY_SCHOLARSHIP_LEVELS = [
    'bachelor' => 'Bachelor’s degree related to my previous education',
    'master' => 'Master’s degree related to my previous education',
];
const ITALY_SCHOLARSHIP_DOCUMENTS = [
    'passport' => ['Valid passport (personal information page)', null],
    'photo' => ['Recent passport-size photograph', null],
    'high_school_diploma' => ['High school diploma (Bachelor’s applicants)', 'bachelor'],
    'bachelor_certificate' => ['Bachelor’s degree certificate (Master’s applicants)', 'master'],
    'transcripts' => ['Academic transcripts or school/university reports', null],
    'english_proof' => ['English language proficiency certificate or other accepted proof', null],
];
const ITALY_SCHOLARSHIP_DECLARATION = 'I confirm that the information and documents provided are accurate and complete to the best of my knowledge.';
const ITALY_SCHOLARSHIP_TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];

function italy_scholarship_staff(mysqli $conn): array
{
    if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
        header('Location: admin-login.php');
        exit;
    }
    require_once __DIR__ . '/role.php';
    $viewer = pcvc_application_report_viewer($conn);
    if (!edu_mandate_can_review($viewer)
        || (function_exists('pcvc_is_viewing_as_company') && pcvc_is_viewing_as_company())) {
        http_response_code(403);
        exit('Admissions staff access required.');
    }
    return $viewer;
}

function italy_scholarship_storage(): string
{
    $directory = dirname(edu_mandate_storage_dir()) . '/italy-scholarship';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The scholarship document storage is unavailable.');
    }
    return $directory;
}

function italy_scholarship_temp(): string
{
    $path = tempnam(italy_scholarship_storage(), 'tmp-');
    if ($path === false) {
        throw new RuntimeException('Could not create a temporary application file.');
    }
    return $path;
}

function italy_scholarship_invite(mysqli $conn, string $token, bool $lock = false): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }
    return $conn->execute_query(
        'SELECT i.id, (i.expires_at > NOW() AND i.revoked_at IS NULL) AS active, a.reference_id
         FROM italy_scholarship_invites i LEFT JOIN italy_scholarship_applications a ON a.invite_id = i.id
         WHERE i.token_hash = ?' . ($lock ? ' FOR UPDATE' : ''),
        [hash('sha256', $token)]
    )->fetch_assoc();
}

function italy_scholarship_text(array $input, string $key): string
{
    return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
}

function italy_scholarship_validate(array $values, string $declaration): void
{
    foreach (ITALY_SCHOLARSHIP_FIELDS + [
        'signature' => ['Signature', 'text', 180], 'signed_on' => ['Date', 'date', 10],
    ] as $key => [$label, $type, $length]) {
        $value = $values[$key];
        if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $length) {
            throw new InvalidArgumentException('Enter a valid ' . mb_strtolower($label) . '.');
        }
        if ($type === 'date') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $date > new DateTimeImmutable('today')) {
                throw new InvalidArgumentException('Enter a valid ' . mb_strtolower($label) . '.');
            }
        }
    }
    if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    if (!preg_match('/^\+?[0-9 ()-]{7,42}$/D', $values['phone']) || strlen(preg_replace('/\D/', '', $values['phone'])) < 7) {
        throw new InvalidArgumentException('Enter a valid phone or WhatsApp number.');
    }
    if (!isset(ITALY_SCHOLARSHIP_LEVELS[$values['program_level']])) {
        throw new InvalidArgumentException('Choose your program level.');
    }
    if ($declaration !== '1') {
        throw new InvalidArgumentException('Confirm the applicant declaration.');
    }
}

function italy_scholarship_store_document(string $label, array $file): string
{
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Upload ' . $label . ' as a PDF, JPG, or PNG up to 8 MB.');
    }
    $source = $file['tmp_name'];
    $bytes = filesize($source);
    $type = array_search((new finfo(FILEINFO_MIME_TYPE))->file($source), ITALY_SCHOLARSHIP_TYPES, true);
    if ($bytes === false || $bytes === 0 || $bytes > EDU_MANDATE_MAX_FILE_BYTES || $type === false) {
        throw new InvalidArgumentException('Upload ' . $label . ' as a PDF, JPG, or PNG up to 8 MB.');
    }
    if ($type !== 'pdf') {
        $image = @getimagesize($source);
        if (!$image || $image[0] * $image[1] > 20000000) {
            throw new InvalidArgumentException('Upload a valid image under 20 megapixels for ' . $label . '.');
        }
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $type;
    $target = italy_scholarship_storage() . '/' . $filename;
    if ($type === 'pdf') {
        require_once __DIR__ . '/global_document_pdf.php';
        try {
            [$readable, $pages] = pcvc_global_pdf_source($source, $target);
            if ($pages < 1 || $pages > 100 || filesize($readable) > EDU_MANDATE_MAX_FILE_BYTES) {
                throw new RuntimeException('Unsupported PDF size.');
            }
            if ($readable === $target) {
                return $filename;
            }
        } catch (Throwable $error) {
            if (is_file($target)) {
                unlink($target);
            }
            throw new InvalidArgumentException('Upload a readable, unlocked PDF up to 8 MB and 100 pages for ' . $label . '.');
        }
    }
    if (!move_uploaded_file($source, $target)) {
        throw new RuntimeException('Could not store the uploaded document.');
    }
    return $filename;
}

function italy_scholarship_submit(mysqli $conn, string $token, array $values, array $files, int $staffId = 0): array
{
    $saved = [];
    try {
        foreach (ITALY_SCHOLARSHIP_DOCUMENTS as $key => [$label, $level]) {
            if ($level === null || $level === $values['program_level']) {
                $saved[$key] = italy_scholarship_store_document($label, $files[$key] ?? []);
            }
        }
        $conn->begin_transaction();
        try {
            $invite = italy_scholarship_invite($conn, $token, true);
            if ($staffId > 0 && !$invite) {
                $conn->execute_query(
                    "INSERT INTO italy_scholarship_invites (token_hash, label, created_by, expires_at)
                     VALUES (?, 'Staff entry', ?, NOW())",
                    [hash('sha256', $token), $staffId]
                );
                $inviteId = (int) $conn->insert_id;
            } elseif (!$invite || !$invite['active'] || $invite['reference_id'] !== null) {
                throw new InvalidArgumentException('This private link is no longer available.');
            } else {
                $inviteId = (int) $invite['id'];
            }
            $reference = 'ITALY27-' . strtoupper(bin2hex(random_bytes(6)));
            $conn->execute_query(
                'INSERT INTO italy_scholarship_applications
                 (invite_id, reference_id, full_name, birth_date, nationality, email, phone, qualification, previous_field, program_level, signature, signed_on)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$inviteId, $reference, $values['full_name'], $values['birth_date'], $values['nationality'],
                    $values['email'], $values['phone'], $values['qualification'], $values['previous_field'],
                    $values['program_level'], $values['signature'], $values['signed_on']]
            );
            $id = (int) $conn->insert_id;
            $insert = $conn->prepare('INSERT INTO italy_scholarship_documents (application_id, kind, filename) VALUES (?, ?, ?)');
            foreach ($saved as $key => $filename) {
                $insert->execute([$id, $key, $filename]);
            }
            $conn->commit();
            return [$id, $reference];
        } catch (Throwable $error) {
            $conn->rollback();
            throw $error;
        }
    } catch (Throwable $error) {
        foreach ($saved as $filename) {
            unlink(italy_scholarship_storage() . '/' . $filename);
        }
        throw $error;
    }
}

function italy_scholarship_application(mysqli $conn, int $id): ?array
{
    return $conn->execute_query('SELECT * FROM italy_scholarship_applications WHERE id = ?', [$id])->fetch_assoc();
}

function italy_scholarship_with_lock(mysqli $conn, int $id, callable $work): mixed
{
    $name = 'italy-scholarship:' . substr(hash('sha256', (string) $conn->query('SELECT DATABASE()')->fetch_row()[0]), 0, 20) . ':' . $id;
    if ((int) $conn->execute_query('SELECT GET_LOCK(?, 0)', [$name])->fetch_row()[0] !== 1) {
        return null;
    }
    try {
        return $work();
    } finally {
        $conn->execute_query('SELECT RELEASE_LOCK(?)', [$name]);
    }
}

function italy_scholarship_send_receipt(mysqli $conn, int $id): void
{
    italy_scholarship_with_lock($conn, $id, static function () use ($conn, $id): void {
        $row = italy_scholarship_application($conn, $id);
        if (!$row || $row['receipt_sent_at'] !== null) {
            return;
        }
        $conn->execute_query('UPDATE italy_scholarship_applications SET receipt_attempted_at = NOW() WHERE id = ?', [$id]);
        require_once __DIR__ . '/mail_smtp.php';
        $reference = $row['reference_id'];
        $result = sendSMTPMailDetailed(
            $row['email'],
            'Italy scholarship application received · ' . $reference,
            '<p>Hello ' . edu_mandate_html($row['full_name']) . ',</p>'
                . '<p>We received your Italy Scholarship application for academic year 2027/2028.</p>'
                . '<p>Your reference number is <strong>' . edu_mandate_html($reference) . '</strong>.</p>'
                . '<p>Parrot Canada Visa Consultant Co. Ltd.</p>',
            [], [], 'edu_mandate_mailer', []
        );
        if ($result['ok']) {
            $conn->execute_query('UPDATE italy_scholarship_applications SET receipt_sent_at = NOW() WHERE id = ?', [$id]);
        }
    });
}

function italy_scholarship_approval_phone(string $entered): string
{
    if (!preg_match('/^\+[1-9][0-9 ()-]{7,26}$/D', $entered)) {
        throw new InvalidArgumentException('Enter one WhatsApp number with its country code, starting with +.');
    }
    $number = preg_replace('/\D/', '', $entered);
    if (strlen($number) < 8 || strlen($number) > 15) {
        throw new InvalidArgumentException('Enter a valid international WhatsApp number.');
    }
    return $number;
}
