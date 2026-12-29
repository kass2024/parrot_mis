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

/** Convert a calendar period from the report's display timezone to UTC bounds. */
function pcvc_missing_doc_history_period(array $query, DateTimeImmutable $today): array
{
    $mode = $query['period'] ?? 'today';
    $params = ['period' => $mode];
    $parse = static function (mixed $value, string $format) use ($today): DateTimeImmutable {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}(?:-[0-9]{2})?$/D', $value)) {
            throw new InvalidArgumentException('Choose valid dates.');
        }
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $today->getTimezone());
        if (!$date || $date->format($format) !== $value) {
            throw new InvalidArgumentException('Choose valid dates.');
        }
        return $date;
    };

    if ($mode === 'range') {
        $first = $parse($query['from'] ?? $today->format('Y-m-d'), 'Y-m-d');
        $last = $parse($query['to'] ?? $today->format('Y-m-d'), 'Y-m-d');
        if ($last < $first) {
            throw new InvalidArgumentException('Through date must be on or after From date.');
        }
        $end = $last->modify('+1 day');
        $caption = $first->format('M j, Y') . ' to ' . $last->format('M j, Y');
        $params += ['from' => $first->format('Y-m-d'), 'to' => $last->format('Y-m-d')];
    } elseif ($mode === 'month') {
        $first = $parse($query['month'] ?? $today->format('Y-m'), 'Y-m');
        $end = $first->modify('first day of next month');
        $caption = $first->format('F Y');
        $params['month'] = $first->format('Y-m');
    } else {
        $first = $today->setTime(0, 0);
        $end = $first->modify('+1 day');
        $caption = $first->format('M j, Y');
        $params['period'] = 'today';
    }

    $utc = new DateTimeZone('UTC');
    return [
        'query' => $params,
        'caption' => $caption,
        'bounds' => [$first->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s')],
    ];
}
