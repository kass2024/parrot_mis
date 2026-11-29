<?php
declare(strict_types=1);

require_once __DIR__ . '/rotman_form.php';

function rotman_application_pdf(array $values): string
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $assets = dirname(__DIR__) . '/assets/rotman';
    $pdf = new Dompdf\Dompdf(new Dompdf\Options([
        'chroot' => $assets,
        'isFontSubsettingEnabled' => true,
    ]));
    $pdf->setPaper([0, 0, ROTMAN_PAGE_WIDTH, ROTMAN_PAGE_HEIGHT]);
    $canvas = $pdf->getCanvas();
    $metrics = $pdf->getFontMetrics();
    if (!$metrics->registerFont(['family' => 'Montserrat', 'weight' => 'normal', 'style' => 'normal'], $assets . '/Montserrat-Regular.ttf')) {
        throw new RuntimeException('Could not load the Rotman form font.');
    }
    $font = $metrics->getFont('Montserrat');
    $navy = [0.08, 0.16, 0.34];
    foreach (rotman_form_pages() as $number => $page) {
        if ($number > 1) {
            $canvas->new_page();
        }
        $canvas->image($assets . '/page-' . $number . '.png', 0, 0, ROTMAN_PAGE_WIDTH, ROTMAN_PAGE_HEIGHT);
        foreach ($page['text'] as $name => [, $x, $y, $width]) {
            $value = $values[$name] ?? '';
            if ($value !== '') {
                $widthAtTenPoints = $metrics->getTextWidth($value, $font, 10);
                $size = 10 * min(1, ($width - 2) / max(1, $widthAtTenPoints));
                $canvas->text($x + 1, $y + 11 - $metrics->getFontBaseline($font, $size), $value, $font, $size);
            }
        }
        foreach ($page['choices'] as $name => $options) {
            foreach ($options as $value => [, $x, $y]) {
                if ($number === 1 && in_array($name, ['november', 'february', 'april', 'summer_camp', 'winter_camp'], true)) {
                    $canvas->rectangle($x, $y, 7, 7, $navy, 0.55);
                }
                if (($values[$name] ?? '') === $value) {
                    $canvas->line($x + 1, $y + 3.5, $x + 3, $y + 5.5, $navy, 1);
                    $canvas->line($x + 3, $y + 5.5, $x + 6, $y + 1, $navy, 1);
                }
            }
        }
    }
    return $pdf->output();
}

function rotman_application_by_id(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT * FROM rotman_applications WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->get_result()->fetch_assoc();
}

/**
 * @param list<string>|null $toEmails Selected TO recipients (whitelist). Always CC infos@.
 */
function rotman_send_approved_application(array $application, ?array $toEmails = null): bool
{
    require_once __DIR__ . '/mail_smtp.php';
    $pdf = rotman_application_pdf(json_decode($application['form_data'], true, 512, JSON_THROW_ON_ERROR));
    $temporary = tempnam(sys_get_temp_dir(), 'rotman-');
    if ($temporary === false) {
        throw new RuntimeException('Could not create the application attachment.');
    }
    $attachment = $temporary . '.pdf';
    if (!rename($temporary, $attachment)) {
        unlink($temporary);
        throw new RuntimeException('Could not name the application attachment.');
    }
    try {
        if (file_put_contents($attachment, $pdf) !== strlen($pdf)) {
            throw new RuntimeException('Could not write the application attachment.');
        }
        $recipients = rotman_normalize_approval_recipients($toEmails ?? rotman_load_recipient_prefs());
        $primary = $recipients[0];
        $extraTo = array_slice($recipients, 1);
        $cc = array_values(array_unique(array_merge($extraTo, [rotman_approval_cc_email()])));
        $reference = $application['reference_id'];
        $result = sendSMTPMailDetailed(
            $primary,
            'Approved Rotman international student application ' . $reference,
            '<p>The approved Rotman international student application ' . rotman_html($reference) . ' is attached.</p>'
                . '<p style="color:#64748b;font-size:13px">To: ' . rotman_html(implode(', ', $recipients))
                . '<br>CC: ' . rotman_html(rotman_approval_cc_email()) . '</p>',
            [['path' => $attachment, 'name' => 'Rotman-' . $reference . '.pdf']],
            [],
            static function () {
                $mail = xander_create_phpmailer_applicant_sender();
                $mail->Timeout = 15;
                $mail->Timelimit = 20;
                return $mail;
            },
            $cc
        );
        return $result['ok'];
    } finally {
        unlink($attachment);
    }
}

function rotman_review_application(
    mysqli $conn,
    int $id,
    int $reviewer,
    string $action,
    callable $send
): string {
    // Serialize changes and sends for this application across review requests.
    $lock = $conn->prepare("SELECT GET_LOCK(CONCAT(DATABASE(), ':rotman:', ?), 0)");
    $lock->execute([$id]);
    if ((int) $lock->get_result()->fetch_row()[0] !== 1) {
        return 'This application is being processed. Please refresh.';
    }
    try {
        $application = rotman_application_by_id($conn, $id);
        if ($application === null) {
            return 'Application not found.';
        }
        if ($action === 'reject') {
            $stmt = $conn->prepare("UPDATE rotman_applications SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'");
            $stmt->execute([$reviewer, $id]);
            return $stmt->affected_rows === 1 ? 'Application rejected.' : 'This application has already been reviewed.';
        }
        if ($action === 'approve' && $application['status'] === 'pending') {
            $stmt = $conn->prepare("UPDATE rotman_applications SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?");
            $stmt->execute([$reviewer, $id]);
            $application['status'] = 'approved';
        }
        if ($application['status'] !== 'approved') {
            return 'Only approved applications can be emailed.';
        }
        if ($application['emailed_at'] !== null) {
            return 'The approved application has already been emailed.';
        }
        $stmt = $conn->prepare('UPDATE rotman_applications SET email_attempted_at = NOW() WHERE id = ?');
        $stmt->execute([$id]);
        try {
            $sent = $send($application);
        } catch (Throwable $error) {
            error_log('Rotman email failed for ' . $application['reference_id'] . ' (' . $error->getCode() . ')');
            $sent = false;
        }
        if (!$sent) {
            return 'Application approved. Email could not be sent. Use Retry email.';
        }
        $stmt = $conn->prepare('UPDATE rotman_applications SET emailed_at = NOW() WHERE id = ?');
        $stmt->execute([$id]);
        return 'Application approved and emailed.';
    } finally {
        $unlock = $conn->prepare("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':rotman:', ?))");
        $unlock->execute([$id]);
    }
}
