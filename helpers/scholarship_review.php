<?php
declare(strict_types=1);

require_once __DIR__ . '/scholarship.php';

function scholarship_logo(): string
{
    return dirname(__DIR__) . '/assets/italy-scholarship/parrot-logo.png';
}

function scholarship_documents(array $program, mysqli $conn, int $id): array
{
    return $conn->execute_query(
        "SELECT kind, filename FROM {$program['tables']}_documents WHERE application_id = ? ORDER BY id",
        [$id]
    )->fetch_all(MYSQLI_ASSOC);
}

function scholarship_cover_pdf(array $program, array $row, array $documents): string
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $documents = array_column($documents, 'filename', 'kind');
    $h = 'edu_mandate_html';
    $logo = base64_encode(file_get_contents(scholarship_logo()));
    $cover = '<meta charset="utf-8"><style>body{font-family:Times,serif;font-size:12pt;color:#000}'
        . 'h1{font-size:18pt;margin:14pt 0 3pt}h2{font-size:14pt;margin:15pt 0 6pt}p{margin:6pt 0}'
        . '.brand td{vertical-align:middle}.brand img{width:56pt;margin-right:12pt}'
        . '.fields td{padding:3pt 0;vertical-align:top}.fields td:first-child{width:37%;font-weight:bold}'
        . 'ul{padding-left:18pt;margin-top:4pt}</style>'
        . '<table class="brand"><tr><td><img src="data:image/png;base64,' . $logo . '" alt=""></td>'
        . '<td><strong>PARROT CANADA VISA CONSULTANT CO. LTD.</strong><br>International Education Services</td></tr></table>'
        . '<h1>' . $h($program['heading']) . '</h1><p><strong>' . $h($program['year']) . '</strong></p>'
        . '<p>Reference ' . $h($row['reference_id']) . '</p><h2>A. Applicant Information</h2><table class="fields">';
    foreach ($program['fields'] as $key => [$label]) {
        $cover .= '<tr><td>' . $h($label) . '</td><td>' . $h($row[$key]) . '</td></tr>';
    }
    $cover .= '</table><h2>B. Program Level</h2><p>' . $h($program['levels'][$row['program_level']])
        . '</p><h2>C. Required Attachments</h2><ul>';
    foreach ($program['documents'] as $kind => [$label, $levels, $required]) {
        if ($levels !== [] && !in_array($row['program_level'], $levels, true)) {
            continue;
        }
        if (!isset($documents[$kind])) {
            if ($required) {
                throw new RuntimeException('A required supporting document is unavailable.');
            }
            continue;
        }
        $cover .= '<li>' . $h($label) . '</li>';
    }
    $cover .= '</ul><h2>D. Applicant Declaration</h2>';
    foreach ($program['declaration'] as $sentence) {
        $cover .= '<p>' . $h($sentence) . '</p>';
    }
    if ($program['country'] === 'china') {
        $cover .= '<p><strong>Applicant?s Full Name</strong> ' . $h($row['full_name']) . '</p>';
    }
    $cover .= '<p><strong>Signature</strong> ' . $h($row['signature']) . ' &nbsp; <strong>Date</strong> ' . $h($row['signed_on']) . '</p>';
    $dompdf = new Dompdf\Dompdf();
    $dompdf->loadHtml($cover, 'UTF-8');
    $dompdf->setPaper('A4');
    $dompdf->render();
    return $dompdf->output();
}

/** Write the completed form followed by all the applicant's documents. */
function scholarship_write_pdf(array $program, mysqli $conn, array $row, string $output): void
{
    $documents = scholarship_documents($program, $conn, (int) $row['id']);
    $cover = scholarship_cover_pdf($program, $row, $documents);
    $coverPath = scholarship_temp($program);
    try {
        if (file_put_contents($coverPath, $cover) !== strlen($cover)) {
            throw new RuntimeException('Could not write the application cover.');
        }
        $pdf = new setasign\Fpdi\Fpdi();
        $pdf->SetTitle($row['reference_id'] . ' - ' . $program['name'] . ' 2027/2028');
        foreach ([$coverPath, ...array_column($documents, 'filename')] as $index => $file) {
            $path = $index === 0 ? $coverPath : edu_mandate_document_path($file, scholarship_storage($program));
            if ($path === null) {
                throw new RuntimeException('A required supporting document is unavailable.');
            }
            if (in_array(pathinfo($path, PATHINFO_EXTENSION), ['jpg', 'png'], true)) {
                [$width, $height] = getimagesize($path);
                $scale = min(190 / $width, 277 / $height);
                $pdf->AddPage('P', 'A4');
                $pdf->Image($path, (210 - $width * $scale) / 2, 10, $width * $scale, $height * $scale);
                continue;
            }
            $pages = $pdf->setSourceFile($path);
            for ($page = 1; $page <= $pages; $page++) {
                $template = $pdf->importPage($page);
                $size = $pdf->getTemplateSize($template);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($template);
            }
        }
        $pdf->Output('F', $output);
    } finally {
        unlink($coverPath);
    }
}

function scholarship_default_recipients(array $program, mysqli $conn): array
{
    $stored = $conn->query("SELECT approval_recipients FROM {$program['tables']}_settings WHERE id = 1")->fetch_row()[0] ?? null;
    return $stored === null ? [] : json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
}

function scholarship_email_approved(array $program, mysqli $conn, array $row): bool
{
    require_once __DIR__ . '/mail_smtp.php';
    $id = (int) $row['id'];
    $reference = $row['reference_id'];
    $recipients = json_decode($row['approval_recipients'], true, 512, JSON_THROW_ON_ERROR);
    $documents = scholarship_documents($program, $conn, $id);
    $temporary = scholarship_temp($program);
    $path = $temporary . '.pdf';
    if (!rename($temporary, $path)) {
        unlink($temporary);
        throw new RuntimeException('Could not name the PDF attachment.');
    }
    try {
        $cover = scholarship_cover_pdf($program, $row, $documents);
        if (file_put_contents($path, $cover) !== strlen($cover)) {
            throw new RuntimeException('Could not write the application PDF.');
        }
        $parts = edu_mandate_attachment_parts($path, $reference, $documents, scholarship_storage($program));
        $count = count($parts);
        $progress = $conn->prepare("UPDATE {$program['tables']}_applications SET email_parts_sent = ? WHERE id = ?");
        for ($index = (int) $row['email_parts_sent']; $index < $count; $index++) {
            $part = $index + 1;
            $suffix = $count > 1 ? ' (part ' . $part . ' of ' . $count . ')' : '';
            $result = sendSMTPMailDetailed(
                $recipients[0],
                'Approved ' . $program['name'] . ' application ' . $reference . $suffix,
                '<p>Attached is the approved ' . edu_mandate_html($program['name']) . ' application package for reference '
                    . edu_mandate_html($reference) . $suffix . '.</p>',
                $parts[$index], [], 'edu_mandate_mailer', array_slice($recipients, 1)
            );
            if (!$result['ok']) {
                return false;
            }
            $progress->execute([$part, $id]);
        }
        return true;
    } finally {
        unlink($path);
    }
}

function scholarship_review(array $program, mysqli $conn, int $id, int $reviewer, string $action, array $recipients = []): string
{
    return scholarship_with_lock($program, $conn, $id, static function () use ($program, $conn, $id, $reviewer, $action, $recipients): string {
        $row = scholarship_application($program, $conn, $id);
        if (!$row) {
            return 'Application not found.';
        }
        if ($action === 'reject' && $row['status'] === 'pending') {
            $conn->execute_query(
                "UPDATE {$program['tables']}_applications SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?",
                [$reviewer, $id]
            );
            return 'Application rejected.';
        }
        if ($row['emailed_at'] !== null) {
            return 'The approved application has already been emailed.';
        }
        if ($row['status'] === 'rejected') {
            return 'This application has already been rejected.';
        }

        if ($action === 'approve' && $row['approval_recipients'] === null) {
            if ($recipients === []) {
                throw new InvalidArgumentException('Enter an approval email for this application or save a default recipient.');
            }
            $row['approval_recipients'] = json_encode($recipients, JSON_THROW_ON_ERROR);
            if ($row['status'] === 'pending') {
                $conn->execute_query(
                    "UPDATE {$program['tables']}_applications SET status = 'approved', approval_recipients = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?",
                    [$row['approval_recipients'], $reviewer, $id]
                );
            } else {
                $conn->execute_query("UPDATE {$program['tables']}_applications SET approval_recipients = ? WHERE id = ?",
                    [$row['approval_recipients'], $id]);
            }
        } elseif ($action !== 'retry' || $row['status'] !== 'approved' || $row['approval_recipients'] === null) {
            return 'Choose approval email recipients to send the application.';
        }

        $conn->execute_query("UPDATE {$program['tables']}_applications SET email_attempted_at = NOW() WHERE id = ?", [$id]);
        try {
            if (scholarship_email_approved($program, $conn, $row)) {
                $conn->execute_query("UPDATE {$program['tables']}_applications SET emailed_at = NOW() WHERE id = ?", [$id]);
                return 'Approved application emailed.';
            }
        } catch (Throwable $error) {
            error_log($program['name'] . ' approval email failed for application ' . $id . ' (' . $error->getCode() . ')');
        }
        return 'Approved. Email delivery is pending and will be retried.';
    }) ?? 'This application is being processed. Refresh and try again.';
}
