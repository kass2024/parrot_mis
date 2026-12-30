<?php
declare(strict_types=1);

require_once __DIR__ . '/edu_mandate_review.php';

require_once __DIR__ . '/scholarship_program.php';

const SCHOLARSHIP_FILE_TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];

function scholarship_staff(mysqli $conn): array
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

function scholarship_storage(array $program): string
{
    $directory = dirname(edu_mandate_storage_dir()) . '/' . $program['route'];
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The scholarship document storage is unavailable.');
    }
    return $directory;
}

function scholarship_temp(array $program): string
{
    $path = tempnam(scholarship_storage($program), 'tmp-');
    if ($path === false) {
        throw new RuntimeException('Could not create a temporary application file.');
    }
    return $path;
}

function scholarship_invite(array $program, mysqli $conn, string $token, bool $lock = false): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }
    return $conn->execute_query(
        "SELECT i.id, (i.expires_at > NOW() AND i.revoked_at IS NULL) AS active, a.reference_id
         FROM {$program['tables']}_invites i LEFT JOIN {$program['tables']}_applications a ON a.invite_id = i.id
         WHERE i.token_hash = ?" . ($lock ? ' FOR UPDATE' : ''),
        [hash('sha256', $token)]
    )->fetch_assoc();
}

function scholarship_text(array $input, string $key): string
{
    return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
}

function scholarship_validate(array $program, array $values, string $declaration): void
{
    foreach ($program['fields'] + [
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
    if (!isset($program['levels'][$values['program_level']])) {
        throw new InvalidArgumentException('Choose your program level.');
    }
    if ($declaration !== '1') {
        throw new InvalidArgumentException('Confirm the applicant declaration.');
    }
}

function scholarship_store_document(array $program, string $label, array $file): string
{
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Upload ' . $label . ' as a PDF, JPG, or PNG up to 8 MB.');
    }
    $source = $file['tmp_name'];
    $bytes = filesize($source);
    $type = array_search((new finfo(FILEINFO_MIME_TYPE))->file($source), SCHOLARSHIP_FILE_TYPES, true);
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
    $target = scholarship_storage($program) . '/' . $filename;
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

function scholarship_submit(array $program, mysqli $conn, string $token, array $values, array $files, int $staffId = 0, bool $shared = false, bool $public = false): array
{
    $saved = [];
    try {
        foreach ($program['documents'] as $key => [$label, $levels, $required]) {
            if ($levels !== [] && !in_array($values['program_level'], $levels, true)) {
                continue;
            }
            $file = $files[$key] ?? [];
            if ($required || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $saved[$key] = scholarship_store_document($program, $label, $file);
            }
        }
        $conn->begin_transaction();
        try {
            $invite = scholarship_invite($program, $conn, $token, true);
            if (($staffId > 0 || $shared || $public) && !$invite) {
                $source = $public ? 'Public form' : ($shared ? 'Shared link' : 'Staff entry');
                $conn->execute_query(
                    "INSERT INTO {$program['tables']}_invites (token_hash, label, created_by, expires_at)
                     VALUES (?, ?, ?, NOW())",
                    [hash('sha256', $token), $source, $staffId]
                );
                $inviteId = (int) $conn->insert_id;
            } elseif (!$invite || !$invite['active'] || $invite['reference_id'] !== null) {
                throw new InvalidArgumentException('This private link is no longer available.');
            } else {
                $inviteId = (int) $invite['id'];
            }
            $reference = $program['reference'] . strtoupper(bin2hex(random_bytes(6)));
            $conn->execute_query(
                "INSERT INTO {$program['tables']}_applications
                 (invite_id, reference_id, full_name, birth_date, nationality, email, phone, qualification, previous_field, program_level, signature, signed_on)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$inviteId, $reference, $values['full_name'], $values['birth_date'], $values['nationality'],
                    $values['email'], $values['phone'], $values['qualification'], $values['previous_field'],
                    $values['program_level'], $values['signature'], $values['signed_on']]
            );
            $id = (int) $conn->insert_id;
            $insert = $conn->prepare("INSERT INTO {$program['tables']}_documents (application_id, kind, filename) VALUES (?, ?, ?)");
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
            unlink(scholarship_storage($program) . '/' . $filename);
        }
        throw $error;
    }
}

function scholarship_application(array $program, mysqli $conn, int $id): ?array
{
    return $conn->execute_query("SELECT * FROM {$program['tables']}_applications WHERE id = ?", [$id])->fetch_assoc();
}

function scholarship_with_lock(array $program, mysqli $conn, int $id, callable $work): mixed
{
    $name = $program['route'] . ':' . substr(hash('sha256', (string) $conn->query('SELECT DATABASE()')->fetch_row()[0]), 0, 20) . ':' . $id;
    if ((int) $conn->execute_query('SELECT GET_LOCK(?, 0)', [$name])->fetch_row()[0] !== 1) {
        return null;
    }
    try {
        return $work();
    } finally {
        $conn->execute_query('SELECT RELEASE_LOCK(?)', [$name]);
    }
}

function scholarship_send_receipt(array $program, mysqli $conn, int $id): void
{
    scholarship_with_lock($program, $conn, $id, static function () use ($program, $conn, $id): void {
        $row = scholarship_application($program, $conn, $id);
        if (!$row || $row['receipt_sent_at'] !== null) {
            return;
        }
        $conn->execute_query("UPDATE {$program['tables']}_applications SET receipt_attempted_at = NOW() WHERE id = ?", [$id]);
        require_once __DIR__ . '/mail_smtp.php';
        $reference = $row['reference_id'];
        $result = sendSMTPMailDetailed(
            $row['email'],
            'Italy scholarship application received · ' . $reference,
            '<p>Hello ' . edu_mandate_html($row['full_name']) . ',</p>'
                . '<p>We received your ' . edu_mandate_html($program['name']) . ' application for academic year 2027/2028.</p>'
                . '<p>Your reference number is <strong>' . edu_mandate_html($reference) . '</strong>.</p>'
                . '<p>Parrot Canada Visa Consultant Co. Ltd.</p>',
            [], [], 'edu_mandate_mailer', []
        );
        if ($result['ok']) {
            $conn->execute_query("UPDATE {$program['tables']}_applications SET receipt_sent_at = NOW() WHERE id = ?", [$id]);
        }
    });
}

function scholarship_shared_token(array $program, mysqli $conn, bool $create = false): string
{
    $read = "SELECT shared_token FROM {$program['tables']}_settings WHERE id = 1";
    $token = $conn->query($read)->fetch_row()[0] ?? '';
    if ($token !== '' || !$create) {
        return $token;
    }
    $conn->execute_query(
        "INSERT INTO {$program['tables']}_settings (id, shared_token) VALUES (1, ?)
         ON DUPLICATE KEY UPDATE shared_token = COALESCE(shared_token, VALUES(shared_token))",
        [bin2hex(random_bytes(32))]
    );
    return $conn->query($read)->fetch_row()[0];
}
