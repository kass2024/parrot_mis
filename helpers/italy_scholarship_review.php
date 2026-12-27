<?php
declare(strict_types=1);

require_once __DIR__ . '/italy_scholarship.php';

function italy_scholarship_logo(): string
{
    return dirname(__DIR__) . '/assets/italy-scholarship/parrot-logo.png';
}

/** Write the completed form followed by all the applicant's documents. */
function italy_scholarship_write_pdf(mysqli $conn, array $row, string $output): void
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $documents = $conn->execute_query(
        'SELECT kind, filename FROM italy_scholarship_documents WHERE application_id = ? ORDER BY id',
        [$row['id']]
    )->fetch_all(MYSQLI_ASSOC);
    $documents = array_column($documents, 'filename', 'kind');
    $h = 'edu_mandate_html';
    $logo = base64_encode(file_get_contents(italy_scholarship_logo()));
    $cover = '<meta charset="utf-8"><style>body{font-family:Times,serif;font-size:12pt;color:#000}'
        . 'h1{font-size:18pt;margin:14pt 0 3pt}h2{font-size:14pt;margin:15pt 0 6pt}p{margin:6pt 0}'
        . '.brand td{vertical-align:middle}.brand img{width:56pt;margin-right:12pt}'
        . '.fields td{padding:3pt 0;vertical-align:top}.fields td:first-child{width:37%;font-weight:bold}'
        . 'ul{padding-left:18pt;margin-top:4pt}</style>'
        . '<table class="brand"><tr><td><img src="data:image/png;base64,' . $logo . '" alt=""></td>'
        . '<td><strong>PARROT CANADA VISA CONSULTANT CO. LTD.</strong><br>International Education Services</td></tr></table>'
        . '<h1>ITALY SCHOLARSHIP APPLICATION FORM</h1><p><strong>Academic Year 2027/2028</strong></p>'
        . '<p>Reference ' . $h($row['reference_id']) . '</p><h2>A. Applicant Information</h2><table class="fields">';
    foreach (ITALY_SCHOLARSHIP_FIELDS as $key => [$label]) {
        $cover .= '<tr><td>' . $h($label) . '</td><td>' . $h($row[$key]) . '</td></tr>';
    }
    $cover .= '</table><h2>B. Program Level</h2><p>' . $h(ITALY_SCHOLARSHIP_LEVELS[$row['program_level']])
        . '</p><h2>C. Required Attachments</h2><ul>';
    foreach (ITALY_SCHOLARSHIP_DOCUMENTS as $kind => [$label, $level]) {
        if ($level !== null && $level !== $row['program_level']) {
            continue;
        }
        if (!isset($documents[$kind])) {
            throw new RuntimeException('A required supporting document is unavailable.');
        }
        $cover .= '<li>' . $h($label) . '</li>';
    }
    $cover .= '</ul><h2>D. Applicant Declaration</h2><p>' . $h(ITALY_SCHOLARSHIP_DECLARATION) . '</p>'
        . '<p><strong>Signature</strong> ' . $h($row['signature']) . ' &nbsp; <strong>Date</strong> ' . $h($row['signed_on']) . '</p>';
    $dompdf = new Dompdf\Dompdf();
    $dompdf->loadHtml($cover, 'UTF-8');
    $dompdf->setPaper('A4');
    $dompdf->render();

    $coverPath = italy_scholarship_temp();
    try {
        if (file_put_contents($coverPath, $dompdf->output()) === false) {
            throw new RuntimeException('Could not write the application cover.');
        }
        $pdf = new setasign\Fpdi\Fpdi();
        $pdf->SetTitle($row['reference_id'] . ' - Italy Scholarship 2027/2028');
        foreach ([$coverPath, ...array_values($documents)] as $index => $file) {
            $path = $index === 0 ? $coverPath : edu_mandate_document_path($file, italy_scholarship_storage());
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

function italy_scholarship_send_whatsapp(mysqli $conn, array $row): bool
{
    require_once __DIR__ . '/staff_warning_letter.php';
    xander_load_env_file();
    $token = trim(xander_env_get('WHATSAPP_ACCESS_TOKEN')) ?: trim(xander_env_get('WHATSAPP_TOKEN'));
    $phoneId = trim(xander_env_get('WHATSAPP_PHONE_NUMBER_ID'));
    $version = trim(xander_env_get('META_GRAPH_VERSION')) ?: 'v21.0';
    if ($token === '' || $phoneId === '') {
        throw new RuntimeException('WhatsApp delivery is not configured.');
    }

    $path = italy_scholarship_temp();
    $name = $row['reference_id'] . '.pdf';
    try {
        italy_scholarship_write_pdf($conn, $row, $path);
        $media = pcvc_swl_whatsapp_upload_media($phoneId, $token, $version, $path, $name);
        if ($media['id'] === '') {
            return false;
        }
        $url = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($phoneId) . '/messages';
        $result = pcvc_swl_whatsapp_deliver_pdf(
            $row['approval_phone'], $url, $token, 'pcvc_document_share', 'en',
            [['type' => 'text', 'text' => 'Admissions Team']], $media['id'], $name, ''
        );
        return $result['sent'];
    } finally {
        unlink($path);
    }
}

function italy_scholarship_review(mysqli $conn, int $id, int $reviewer, string $action, string $phone): string
{
    return italy_scholarship_with_lock($conn, $id, static function () use ($conn, $id, $reviewer, $action, $phone): string {
        $row = italy_scholarship_application($conn, $id);
        if (!$row) {
            return 'Application not found.';
        }
        if ($row['status'] === 'pending') {
            if ($action === 'reject') {
                $conn->execute_query(
                    "UPDATE italy_scholarship_applications SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?",
                    [$reviewer, $id]
                );
                return 'Application rejected.';
            }
            if ($action !== 'approve') {
                return 'Approve the application before sending it.';
            }
            $row['approval_phone'] = italy_scholarship_approval_phone($phone);
            $conn->execute_query(
                "UPDATE italy_scholarship_applications SET status = 'approved', approval_phone = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?",
                [$row['approval_phone'], $reviewer, $id]
            );
        } elseif ($row['status'] !== 'approved') {
            return 'Only pending applications can be approved.';
        } elseif ($row['whatsapp_sent_at'] !== null) {
            return 'The approved application has already been sent.';
        } elseif ($action !== 'retry') {
            return 'Use Retry WhatsApp to send the approved application to the saved number.';
        }

        $conn->execute_query('UPDATE italy_scholarship_applications SET whatsapp_attempted_at = NOW() WHERE id = ?', [$id]);
        try {
            if (italy_scholarship_send_whatsapp($conn, $row)) {
                $conn->execute_query('UPDATE italy_scholarship_applications SET whatsapp_sent_at = NOW() WHERE id = ?', [$id]);
                return 'Approved and sent to the selected WhatsApp number.';
            }
        } catch (Throwable $error) {
            error_log('Italy Scholarship WhatsApp failed for application ' . $id . ' (' . $error->getCode() . ')');
        }
        return 'Approved. WhatsApp delivery is pending. Use Retry WhatsApp to try again.';
    }) ?? 'This application is being processed. Refresh and try again.';
}
