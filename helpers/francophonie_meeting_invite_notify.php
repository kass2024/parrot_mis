<?php
declare(strict_types=1);

require_once __DIR__ . '/mail_smtp.php';
require_once __DIR__ . '/francophonie_mobility_notify.php';
require_once __DIR__ . '/zoom_meeting_sdk.php';
require_once __DIR__ . '/../includes/company_branding.php';

/**
 * @param array<string, mixed> $meeting
 */
function fm_meeting_invitation_email_html(
    string $recipientName,
    array $meeting,
    string $customMessage = ''
): string {
    $brand = htmlspecialchars(PCVC_COMPANY_DISPLAY_NAME, ENT_QUOTES, 'UTF-8');
    $name = htmlspecialchars($recipientName !== '' ? $recipientName : 'Applicant', ENT_QUOTES, 'UTF-8');
    $topic = htmlspecialchars((string) ($meeting['topic'] ?? 'Meeting'), ENT_QUOTES, 'UTF-8');
    $joinUrlRaw = fm_meeting_normalize_public_url((string) ($meeting['join_url'] ?? ''));
    $joinUrlAttr = htmlspecialchars($joinUrlRaw, ENT_QUOTES, 'UTF-8');
    $meetingNumber = htmlspecialchars((string) ($meeting['meeting_number'] ?? ''), ENT_QUOTES, 'UTF-8');
    $primary = PCVC_BRAND_PRIMARY;
    $accent = PCVC_BRAND_ACCENT;
    $secondary = PCVC_BRAND_SECONDARY;

    $when = '';
    if (!empty($meeting['start_time_display'])) {
        $when = htmlspecialchars((string) $meeting['start_time_display'], ENT_QUOTES, 'UTF-8');
    }

    $duration = (int) ($meeting['duration'] ?? 60);
    $extra = '';
    if (trim($customMessage) !== '') {
        $extra = '<div style="background:#f8fafc;border-left:4px solid ' . $accent . ';padding:14px 16px;margin:20px 0;border-radius:0 8px 8px 0">'
            . '<p style="margin:0;color:#334155;line-height:1.6">' . nl2br(htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8')) . '</p></div>';
    }

    $roomRow = $meetingNumber !== ''
        ? '<tr><td style="padding:8px;border-bottom:1px solid #e2e8f0"><strong>Room</strong></td><td style="padding:8px;border-bottom:1px solid #e2e8f0;font-family:monospace">' . $meetingNumber . '</td></tr>'
        : '';

    $inner = "
      <div style='text-align:center;margin:0 0 18px'>
        <div style='display:inline-block;padding:6px 12px;border-radius:999px;background:#e8f1ff;color:{$primary};font-size:12px;font-weight:700;letter-spacing:.02em'>{$brand} · Secure meeting</div>
      </div>
      <p style='font-size:16px'>Dear {$name},</p>
      <p>You are invited to an online information session hosted by <strong>{$brand}</strong>.</p>
      {$extra}
      <table style='width:100%;border-collapse:collapse;margin:20px 0;font-size:14px'>
        <tr><td style='padding:8px;border-bottom:1px solid #e2e8f0;width:38%'><strong>Topic</strong></td><td style='padding:8px;border-bottom:1px solid #e2e8f0'>{$topic}</td></tr>
        " . ($when !== '' ? "<tr><td style='padding:8px;border-bottom:1px solid #e2e8f0'><strong>Date &amp; time</strong></td><td style='padding:8px;border-bottom:1px solid #e2e8f0'>{$when}</td></tr>" : '') . "
        <tr><td style='padding:8px;border-bottom:1px solid #e2e8f0'><strong>Duration</strong></td><td style='padding:8px;border-bottom:1px solid #e2e8f0'>{$duration} minutes</td></tr>
        {$roomRow}
        <tr><td style='padding:8px;border-bottom:1px solid #e2e8f0'><strong>Access</strong></td><td style='padding:8px;border-bottom:1px solid #e2e8f0'>Enter your name and email to join</td></tr>
      </table>
      <p style='text-align:center;margin:28px 0'>
        <a href='{$joinUrlAttr}' style='display:inline-block;background:linear-gradient(135deg,{$primary},{$secondary});color:#fff;text-decoration:none;padding:14px 32px;border-radius:8px;font-weight:600;font-size:16px'>Join meeting</a>
      </p>
      <p style='font-size:13px;color:#64748b;text-align:center;margin:-12px 0 20px'>Opens on {$brand} — enter your name and email to enter the room. No Zoom app required.</p>
      <p style='font-size:13px;color:#64748b;word-break:break-all'>Or copy this link: <a href='{$joinUrlAttr}' style='color:{$secondary}'>{$joinUrlAttr}</a></p>
      <p style='font-size:13px;color:#64748b;margin-top:20px'>Please join a few minutes early. If you have technical issues, reply to this email.</p>";

    return fm_email_wrap('Meeting Invitation — ' . PCVC_COMPANY_DISPLAY_NAME, $inner);
}

/**
 * Try staff-contract SMTP first, then finance/admission fallbacks.
 *
 * @return array{ok: bool, error?: string}
 */
function fm_send_meeting_invitation_email(
    string $to,
    string $recipientName,
    array $meeting,
    string $customMessage = ''
): array {
    $subject = PCVC_COMPANY_DISPLAY_NAME . ' meeting invitation: ' . trim((string) ($meeting['topic'] ?? 'Information session'));
    $html = fm_meeting_invitation_email_html($recipientName, $meeting, $customMessage);
    $bcc = fm_office_bcc_list();

    $mailers = [
        static fn () => pcvc_staff_contract_smtp_mailer(PCVC_COMPANY_DISPLAY_NAME),
        static fn () => pcvc_finance_smtp_mailer(PCVC_COMPANY_DISPLAY_NAME),
        static fn () => app_admission_mailer(),
    ];

    $errors = [];
    foreach ($mailers as $factory) {
        $result = sendSMTPMailDetailed($to, $subject, $html, [], $bcc, $factory);
        if (!empty($result['ok'])) {
            return $result;
        }
        $errors[] = trim((string) ($result['error'] ?? 'SMTP failed'));
    }

    return ['ok' => false, 'error' => implode(' · ', array_filter($errors)) ?: 'SMTP send failed'];
}
