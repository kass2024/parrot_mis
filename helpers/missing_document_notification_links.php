<?php
declare(strict_types=1);

function pcvc_missing_doc_create_share(mysqli $conn, ?int $staffId): string
{
    $token = bin2hex(random_bytes(32));
    $conn->execute_query(
        'INSERT INTO missing_document_notification_shares (token_hash, created_by, created_at, expires_at)
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 7 DAY)',
        [hash('sha256', $token), $staffId]
    );
    return $token;
}

function pcvc_missing_doc_active_share(mysqli $conn, mixed $token): bool
{
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return false;
    }
    return (bool) $conn->execute_query(
        'SELECT 1 FROM missing_document_notification_shares
         WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() LIMIT 1',
        [hash('sha256', $token)]
    )->fetch_row();
}
