<?php
declare(strict_types=1);

/** Email the admission letters and retain a copy on the application. */
header('Content-Type: text/plain; charset=UTF-8');
session_start();

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/admission_report.php';
require_once __DIR__ . '/helpers/admission_pcloud.php';
require_once __DIR__ . '/helpers/mailer.php';

use PHPMailer\PHPMailer\Exception as MailException;

$expected = $_SESSION['admission_mail_csrf'] ?? '';
$submitted = $_POST['csrf'] ?? null;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $expected === '' || !is_string($submitted) || !hash_equals($expected, $submitted)) {
    http_response_code(403);
    exit('Refresh Applicants Management and try again.');
}
$viewer = pcvc_application_report_viewer($conn);

$id = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$table = is_string($_POST['table'] ?? null) ? $_POST['table'] : '';
$email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
if (!$id || !isset(PCVC_ADMISSION_SOURCES[$table])) {
    exit('Choose a valid application.');
}
$allowed = $viewer['id'] > 0 && $viewer['role'] !== '' && stripos($viewer['role'], 'university') === false && (
    $table === 'student_applications'
        ? pcvc_viewer_can_see_application($conn, $id, $viewer)
        : pcvc_admission_report_can_view($viewer)
);
if (!$allowed) {
    http_response_code(403);
    exit('You do not have access to this application.');
}
$uploader = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
session_write_close();

$fields = match ($table) {
    'student_applications' => 'first_name, last_name, masters_program',
    'malta_applications' => 'name AS first_name, surname AS last_name, degree_program AS masters_program',
    'turkey_applications' => 'first_name, last_name, NULL AS masters_program',
};
$row = $conn->execute_query("SELECT {$fields}, email FROM {$table} WHERE id = ?", [$id])->fetch_assoc();
if (!$row) {
    exit('Application record not found.');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strcasecmp($email, trim((string) $row['email'])) !== 0) {
    exit('Confirm the applicant email in Applicants Management and try again.');
}

$universityIds = $_POST['university_id'] ?? [];
$files = $_FILES['letters'] ?? [];
if (!is_array($universityIds) || !is_array($files['error'] ?? null)) {
    exit('Add a university and attach its PDF admission letter.');
}

xander_load_env_file();
if (xander_env_get('SMTP_PASSWORD') === '') {
    error_log('Admission email failed: SMTP_PASSWORD is not configured.');
    exit('The admission email service is not configured.');
}

$admissions = [];
$committed = false;
$mailSent = false;
$transaction = false;

try {
    $directory = pcvc_admission_letter_directory();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Admission letter storage is unavailable.');
    }
    $university = $conn->prepare('SELECT name FROM universities WHERE id = ?');
    $mime = new finfo(FILEINFO_MIME_TYPE);
    $inputs = max(count($universityIds), count($files['error']));
    for ($index = 0; $index < $inputs; $index++) {
        $uid = (int) ($universityIds[$index] ?? 0);
        $error = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;
        if ($uid < 1 && $error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($uid < 1) {
            throw new InvalidArgumentException('Each admission letter needs a university selected.');
        }
        $temporary = $files['tmp_name'][$index] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($temporary) || !is_uploaded_file($temporary)) {
            throw new InvalidArgumentException('Upload a PDF admission letter for each selected university.');
        }
        if ($mime->file($temporary) !== 'application/pdf') {
            throw new InvalidArgumentException('Only PDF files are allowed for admission letters.');
        }
        $university->execute([$uid]);
        $name = $university->get_result()->fetch_column();
        if (!is_string($name) || $name === '') {
            throw new InvalidArgumentException('Choose a valid university for each admission letter.');
        }

        $original = (string) ($files['name'][$index] ?? '');
        $original = preg_replace('/[^a-zA-Z0-9 _-]+/', '_', pathinfo($original, PATHINFO_FILENAME)) ?? '';
        $safeUniversity = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $name) ?: 'university';
        $attachment = substr(trim($original, ' _') ?: 'Admission', 0, 85) . '_' . substr($safeUniversity, 0, 85) . '.pdf';
        $storage = bin2hex(random_bytes(16)) . '.pdf';
        $path = $directory . '/' . $storage;
        if (!move_uploaded_file($temporary, $path)) {
            throw new RuntimeException('Could not save an uploaded admission letter.');
        }
        $admissions[] = [
            'name' => $name, 'path' => $path, 'attachment' => $attachment, 'storage' => $storage,
        ];
    }
    if ($admissions === []) {
        throw new InvalidArgumentException('Add at least one university and attach its PDF letter.');
    }

    foreach ($admissions as $index => $admission) {
        $admissions[$index]['hash'] = hash_file('sha256', $admission['path']);
        try {
            $admissions[$index]['pcloud'] = pcvc_admission_pcloud_upload($admission['path'], $admission['storage']);
        } catch (Throwable $error) {
            error_log('Admission pCloud upload failed for application ' . $id . ': ' . $error->getCode());
            throw new InvalidArgumentException('Could not save the admission letters to pCloud. Try again before sending.');
        }
    }

    $name = trim($row['first_name'] . ' ' . $row['last_name']);
    $h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $universities = '';
    foreach ($admissions as $admission) {
        $universities .= '<li><strong>' . $h($admission['name']) . '</strong></li>';
    }
    $program = $row['masters_program'] ? '<p>Program context: <em>' . $h($row['masters_program']) . '</em></p>' : '';

    $mail = app_admission_mailer();
    $mail->addAddress($email, $name);
    $count = count($admissions);
    $mail->Subject = $count > 1 ? "Your admission letters ({$count} universities)" : 'Your admission letter — ' . $admissions[0]['name'];
    $mail->Body = '<p>Dear ' . $h($name) . ',</p>'
        . '<p>Congratulations! You have been <strong>admitted</strong> to the following institution(s):</p>'
        . '<ul>' . $universities . '</ul>' . $program
        . '<p>Please find your official admission letter(s) attached to this email.</p>'
        . '<p>If you have any questions, feel free to reach out.</p>'
        . '<p>Warm regards,<br><strong>Parrot Canada Visa Consultant Team</strong></p>';
    foreach ($admissions as $admission) {
        $mail->addAttachment($admission['path'], $admission['attachment']);
    }

    $columns = array_column($conn->query("SHOW COLUMNS FROM {$table}")->fetch_all(MYSQLI_ASSOC), 'Field');
    $reset = array_intersect(pcvc_application_status_priority(), $columns);
    if (!in_array('admit', $reset, true)) {
        throw new RuntimeException('The Admit status is unavailable.');
    }
    $assignments = array_map(static fn (string $flag): string => $flag . ($flag === 'admit' ? ' = 1' : ' = 0'), $reset);
    $conn->begin_transaction();
    $transaction = true;
    $locked = $conn->execute_query("SELECT email FROM {$table} WHERE id = ? FOR UPDATE", [$id])->fetch_row();
    if (!$locked || strcasecmp($email, trim((string) $locked[0])) !== 0) {
        throw new InvalidArgumentException('The application changed. Refresh Applicants Management and try again.');
    }
    $save = $conn->prepare(
        'INSERT INTO applicant_admission_letters
         (application_source, application_id, university_name, original_name, storage_name, uploaded_by, pcloud_file_id, content_sha256)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $archiveIds = [];
    foreach ($admissions as $admission) {
        $save->execute([$table, $id, $admission['name'], $admission['attachment'], $admission['storage'], $uploader,
            $admission['pcloud'], $admission['hash']]);
        $archiveIds[] = (int)$conn->insert_id;
    }
    if (!$mail->send()) {
        throw new RuntimeException('The admission email could not be sent.');
    }
    $mailSent = true;
    $archiveList = implode(',', $archiveIds);
    $conn->execute_query("UPDATE applicant_admission_letters SET sent_at = UTC_TIMESTAMP(), sent_message_id = ?
        WHERE id IN ({$archiveList})", [$mail->getLastMessageID()]);
    $conn->execute_query("UPDATE {$table} SET " . implode(', ', $assignments) . ' WHERE id = ?', [$id]);
    $conn->commit();
    $committed = true;
    echo 'ok';
} catch (InvalidArgumentException $error) {
    echo $error->getMessage();
} catch (MailException $error) {
    error_log('Admission email failed: ' . $error->getMessage());
    if (stripos($error->getMessage(), 'authenticate') !== false || stripos($error->getMessage(), '535') !== false) {
        echo 'The admission email service could not sign in.';
    } else {
        echo 'mail_error';
    }
} catch (Throwable $error) {
    error_log('Admission email or archive failed for application ' . $id . ': ' . $error->getCode());
    echo $mailSent ? 'The email was sent, but the application archive could not be finalized.'
        : 'The admission letters could not be sent and saved. Please try again.';
} finally {
    if (!$committed) {
        try {
            if ($transaction) {
                $conn->rollback();
            }
        } finally {
            if (!$mailSent) {
                foreach ($admissions as $admission) {
                    @unlink($admission['path']);
                    if (isset($admission['pcloud'])) {
                        try {
                            pcvc_admission_pcloud_request('deletefile', ['fileid' => $admission['pcloud']]);
                        } catch (Throwable $error) {
                            error_log('Could not remove an incomplete pCloud admission archive: ' . $error->getCode());
                        }
                    }
                }
            }
        }
    }
}
