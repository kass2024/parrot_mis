<?php
declare(strict_types=1);

function pcvc_missing_doc_history_begin(
    mysqli $conn,
    int $applicationId,
    int $staffId,
    string $studentName,
    array $labels,
    bool $sendWhatsapp,
    bool $sendEmail,
    string $phone,
    string $email
): int {
    $staff = $conn->execute_query(
        "SELECT COALESCE(NULLIF(TRIM(full_name), ''), NULLIF(TRIM(CONCAT_WS(' ', first_name, last_name)), ''),
            NULLIF(TRIM(username), '')) FROM admins WHERE id = ?",
        [$staffId]
    )->fetch_column();
    $normalizedPhone = preg_replace('/[^+0-9]/', '', $phone);
    $conn->execute_query(
        'INSERT INTO missing_document_notifications
            (application_id, staff_admin_id, staff_name, student_name, document_labels, whatsapp_recipient,
             email_recipient, whatsapp_status, email_status, requested_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))',
        [
            $applicationId, $staffId, mb_substr($staff ?: 'Account #' . $staffId, 0, 180),
            mb_substr($studentName, 0, 255), json_encode(array_values($labels), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $sendWhatsapp && $normalizedPhone !== '' ? substr($normalizedPhone, 0, 32) : null,
            $sendEmail && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            $sendWhatsapp ? 'pending' : 'not_requested', $sendEmail ? 'pending' : 'not_requested',
        ]
    );
    return (int) $conn->insert_id;
}

function pcvc_missing_doc_history_record_result(mysqli $conn, int $id, string $channel, array $result): void
{
    if ($id < 1) {
        return;
    }
    try {
        if ($channel === 'whatsapp') {
            $status = match (true) {
                !empty($result['sent']) => 'sent',
                !empty($result['not_on_whatsapp']) => 'skipped',
                default => 'failed',
            };
            $to = $result['to'] ?? '';
            $conn->execute_query(
                'UPDATE missing_document_notifications SET whatsapp_status = ?,
                    whatsapp_recipient = COALESCE(NULLIF(?, \'\'), whatsapp_recipient) WHERE id = ?',
                [$status, $to, $id]
            );
        } else {
            $conn->execute_query(
                'UPDATE missing_document_notifications SET email_status = ? WHERE id = ?',
                [empty($result['sent']) ? 'failed' : 'sent', $id]
            );
        }
    } catch (Throwable $error) {
        error_log('Could not record missing-document notification result for event ' . $id . ' (' . $error->getCode() . ').');
    }
}
