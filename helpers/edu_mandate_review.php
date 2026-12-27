<?php
declare(strict_types=1);

require_once __DIR__ . '/edu_mandate.php';

const EDU_MANDATE_APPROVAL_EMAIL = 'ukipi2023@gmail.com';
const EDU_MANDATE_APPROVAL_CC = 'infos@visaconsultantcanada.com';
const EDU_MANDATE_MAIL_PART_BYTES = 15 * 1024 * 1024;

function edu_mandate_recipients(string $value, bool $allowEmpty = false, bool $includesOfficeCc = true): array
{
    $list = preg_split('/[\s,;]+/', strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $list = array_values(array_unique($list));
    if ((!$allowEmpty && $list === []) || count($list) > 5) {
        throw new InvalidArgumentException('Enter one to five approval email addresses.');
    }
    foreach ($list as $email) {
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || ($includesOfficeCc && $email === EDU_MANDATE_APPROVAL_CC)) {
            throw new InvalidArgumentException('Enter valid approval recipient addresses.'
                . ($includesOfficeCc ? ' The office CC is added automatically.' : ''));
        }
    }
    return $list;
}

function edu_mandate_approval_defaults(mysqli $conn): array
{
    $row = $conn->query('SELECT approval_recipients FROM edu_mandate_settings WHERE id = 1')->fetch_assoc();
    return $row ? json_decode($row['approval_recipients'], true, 512, JSON_THROW_ON_ERROR) : [EDU_MANDATE_APPROVAL_EMAIL];
}

function edu_mandate_application(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare(
        'SELECT a.*, p.title, p.study_level, p.campus, i.name AS institution, i.country
         FROM edu_mandate_applications a JOIN edu_mandate_programs p ON p.id = a.program_id
         JOIN edu_mandate_institutions i ON i.id = p.institution_id WHERE a.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->get_result()->fetch_assoc();
}

function edu_mandate_with_mail_lock(mysqli $conn, int $id, callable $work): mixed
{
    $lock = $conn->prepare("SELECT GET_LOCK(CONCAT(DATABASE(), ':edu-mandate:', ?), 0)");
    $lock->execute([$id]);
    if ((int) $lock->get_result()->fetch_row()[0] !== 1) {
        return null;
    }
    try {
        return $work();
    } finally {
        $unlock = $conn->prepare("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':edu-mandate:', ?))");
        $unlock->execute([$id]);
    }
}

function edu_mandate_mailer()
{
    $mail = xander_create_phpmailer_applicant_sender();
    $mail->Timeout = 12;
    $mail->getSMTPInstance()->Timelimit = 18;
    return $mail;
}

function edu_mandate_send_receipt(mysqli $conn, int $id): void
{
    edu_mandate_with_mail_lock($conn, $id, static function () use ($conn, $id): void {
        $application = edu_mandate_application($conn, $id);
        if (!$application || !$application['receipt_queued_at'] || $application['receipt_sent_at']) {
            return;
        }
        $stmt = $conn->prepare('UPDATE edu_mandate_applications SET receipt_attempted_at = NOW() WHERE id = ?');
        $stmt->execute([$id]);
        require_once __DIR__ . '/mail_smtp.php';
        $reference = $application['reference_id'];
        $result = sendSMTPMailDetailed(
            $application['email'],
            'EDU Mandate application received · ' . $reference,
            '<p>Hello ' . edu_mandate_html($application['full_name']) . ',</p>'
                . '<p>We received your EDU Mandate application for '
                . edu_mandate_html($application['title'] . ' at ' . $application['institution'])
                . '.</p><p>Your reference number is <strong>' . edu_mandate_html($reference) . '</strong>.</p>'
                . '<p>Our admissions team will review your application.</p><p>Parrot Canada Visa Consultant</p>',
            [],
            [],
            'edu_mandate_mailer',
            []
        );
        if ($result['ok']) {
            $stmt = $conn->prepare('UPDATE edu_mandate_applications SET receipt_sent_at = NOW() WHERE id = ?');
            $stmt->execute([$id]);
        }
    });
}

function edu_mandate_application_pdf(array $application, array $documents): string
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $fields = [
        'Student' => $application['full_name'],
        'Email' => $application['email'],
        'Phone or WhatsApp' => $application['phone'],
        'Country of residence' => $application['residence'],
        'Highest qualification' => $application['highest_qualification'],
        'Study destination' => $application['country'],
        'Institution' => $application['institution'],
        'Program' => $application['title'],
        'Study level' => $application['study_level'] === 'Not specified' ? '' : $application['study_level'],
        'Campus' => $application['campus'],
        'Specialization' => $application['specialization'],
        'Submitted' => $application['created_at'],
    ];
    $html = '<meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;color:#1c3028;font-size:11pt}'
        . 'h1{color:#123c32;font-size:23pt}table{width:100%;border-collapse:collapse}td,th{padding:9px;border-bottom:1px solid #d9e5de}'
        . 'th{text-align:left;width:34%;background:#eff5f1}h2{font-size:14pt}</style>'
        . '<h1>EDU Mandate application</h1><p>Parrot Canada Visa Consultant Co. Ltd</p><p>Reference '
        . edu_mandate_html($application['reference_id']) . '</p><table>';
    foreach (array_filter($fields, static fn(string $value): bool => $value !== '') as $label => $value) {
        $html .= '<tr><th>' . edu_mandate_html($label) . '</th><td>' . edu_mandate_html($value) . '</td></tr>';
    }
    $html .= '</table><h2>Supporting documents</h2>';
    if ($documents === []) {
        $html .= '<p>No documents attached.</p>';
    } else {
        $html .= '<ul>';
        foreach ($documents as $document) {
            $html .= '<li>' . edu_mandate_html(EDU_MANDATE_DOCUMENTS[$document['kind']][0]) . '</li>';
        }
        $html .= '</ul>';
    }
    $pdf = new Dompdf\Dompdf();
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4');
    $pdf->render();
    return $pdf->output();
}

function edu_mandate_attachment_parts(string $pdfPath, string $reference, array $documents, ?string $storageDirectory = null): array
{
    $parts = [[['path' => $pdfPath, 'name' => $reference . '.pdf']]];
    $size = filesize($pdfPath);
    if ($size === false) {
        throw new RuntimeException('The application PDF is unavailable.');
    }
    foreach ($documents as $index => $document) {
        $path = edu_mandate_document_path($document['filename'], $storageDirectory);
        $bytes = $path !== null ? filesize($path) : false;
        if ($bytes === false) {
            throw new RuntimeException('A supporting document is unavailable.');
        }
        if ($size + $bytes > EDU_MANDATE_MAIL_PART_BYTES) {
            $parts[] = [];
            $size = 0;
        }
        $name = str_replace('_', '-', $document['kind']) . '-' . ($index + 1) . '.' . pathinfo($path, PATHINFO_EXTENSION);
        $parts[array_key_last($parts)][] = ['path' => $path, 'name' => $name];
        $size += $bytes;
    }
    return $parts;
}

function edu_mandate_email_approved(mysqli $conn, array $application): bool
{
    require_once __DIR__ . '/mail_smtp.php';
    $id = (int) $application['id'];
    $reference = $application['reference_id'];
    $documents = edu_mandate_document_groups($conn, [$application])[$id] ?? [];
    $recipients = json_decode($application['approval_recipients'], true, 512, JSON_THROW_ON_ERROR);
    $temporary = tempnam(sys_get_temp_dir(), 'edu-mandate-');
    if ($temporary === false) {
        throw new RuntimeException('Could not create a PDF attachment.');
    }
    $path = $temporary . '.pdf';
    if (!rename($temporary, $path)) {
        unlink($temporary);
        throw new RuntimeException('Could not name the PDF attachment.');
    }
    try {
        $pdf = edu_mandate_application_pdf($application, $documents);
        if (file_put_contents($path, $pdf) !== strlen($pdf)) {
            throw new RuntimeException('Could not write the PDF attachment.');
        }
        $parts = edu_mandate_attachment_parts($path, $reference, $documents);
        $count = count($parts);
        $cc = array_merge(array_slice($recipients, 1), [EDU_MANDATE_APPROVAL_CC]);
        $progress = $conn->prepare('UPDATE edu_mandate_applications SET email_parts_sent = ? WHERE id = ?');
        for ($index = (int) $application['email_parts_sent']; $index < $count; $index++) {
            $number = $index + 1;
            $suffix = $count > 1 ? ' (part ' . $number . ' of ' . $count . ')' : '';
            $result = sendSMTPMailDetailed(
                $recipients[0],
                'Approved EDU Mandate application ' . $reference . $suffix,
                '<p>Attached is the approved EDU Mandate application package for reference ' . edu_mandate_html($reference) . '.</p>',
                $parts[$index],
                [],
                'edu_mandate_mailer',
                $cc
            );
            if (!$result['ok']) {
                return false;
            }
            $progress->execute([$number, $id]);
        }
        return true;
    } finally {
        unlink($path);
    }
}

function edu_mandate_review(mysqli $conn, int $id, int $reviewer, string $action, array $recipients = []): string
{
    return edu_mandate_with_mail_lock($conn, $id, static function () use ($conn, $id, $reviewer, $action, $recipients): string {
        $application = edu_mandate_application($conn, $id);
        if (!$application) {
            return 'Application not found.';
        }
        if ($action === 'reject') {
            $stmt = $conn->prepare("UPDATE edu_mandate_applications SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'");
            $stmt->execute([$reviewer, $id]);
            return $stmt->affected_rows ? 'Application rejected.' : 'This application has already been reviewed.';
        }
        if ($action === 'approve' && $application['status'] === 'pending') {
            if ($recipients === []) {
                throw new InvalidArgumentException('Enter an approval email for this application or save a default recipient.');
            }
            $json = json_encode($recipients, JSON_THROW_ON_ERROR);
            $stmt = $conn->prepare("UPDATE edu_mandate_applications SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), approval_recipients = ? WHERE id = ?");
            $stmt->execute([$reviewer, $json, $id]);
            $application['status'] = 'approved';
            $application['approval_recipients'] = $json;
        }
        if ($application['status'] !== 'approved') {
            return 'Only approved applications can be emailed.';
        }
        if ($application['emailed_at'] !== null) {
            return 'The approved application has already been emailed.';
        }
        $attempt = $conn->prepare('UPDATE edu_mandate_applications SET email_attempted_at = NOW() WHERE id = ?');
        $attempt->execute([$id]);
        try {
            if (edu_mandate_email_approved($conn, $application)) {
                $stmt = $conn->prepare('UPDATE edu_mandate_applications SET emailed_at = NOW() WHERE id = ?');
                $stmt->execute([$id]);
                return 'Application approved and emailed.';
            }
        } catch (Throwable $error) {
            error_log('EDU Mandate approval email failed for application ' . $id . ' (' . $error->getCode() . ')');
        }
        return 'Application approved. Email delivery is pending and will be retried.';
    }) ?? 'This application is being processed. Please refresh.';
}
