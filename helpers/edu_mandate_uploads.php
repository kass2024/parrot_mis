<?php
declare(strict_types=1);

require_once __DIR__ . '/edu_mandate.php';

const EDU_MANDATE_UPLOAD_LIMIT = 20;

function edu_mandate_upload_key(mixed $key): bool
{
    return is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key) === 1;
}

function edu_mandate_upload_owner(string $token, string $batch): string
{
    return hash_hmac('sha256', $batch, $token);
}

function edu_mandate_pending_uploads(mysqli $conn, string $owner, array $ids, bool $lock = false): array
{
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(
        "SELECT id, kind, filename, display_name FROM edu_mandate_pending_uploads
         WHERE owner = ? AND id IN ($placeholders) AND created_at >= NOW() - INTERVAL 1 DAY
         ORDER BY created_at, id" . ($lock ? ' FOR UPDATE' : '')
    );
    $stmt->execute([$owner, ...$ids]);
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function edu_mandate_stage_upload(mysqli $conn, string $owner, string $id, string $kind, array $file): array
{
    $existing = edu_mandate_pending_uploads($conn, $owner, [$id])[0] ?? null;
    if ($existing && $existing['kind'] === $kind) {
        return $existing;
    }
    $count = $conn->prepare('SELECT COUNT(*) FROM edu_mandate_pending_uploads WHERE owner = ?');
    $count->execute([$owner]);
    if ((int) $count->get_result()->fetch_row()[0] >= EDU_MANDATE_UPLOAD_LIMIT) {
        throw new InvalidArgumentException('Remove an uploaded file before adding another. The limit is 20 files.');
    }
    $filename = edu_mandate_store_document($kind, $file);
    if ($filename === '') {
        throw new InvalidArgumentException('Choose a file to upload.');
    }
    $original = is_string($file['name'] ?? null) ? $file['name'] : 'Document';
    $name = basename(str_replace('\\', '/', mb_scrub($original, 'UTF-8')));
    $name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? ''), 0, 200) ?: 'Document';
    try {
        $stmt = $conn->prepare('INSERT INTO edu_mandate_pending_uploads (owner, id, kind, filename, display_name) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$owner, $id, $kind, $filename, $name]);
    } catch (Throwable $error) {
        unlink(edu_mandate_storage_dir() . '/' . $filename);
        throw $error;
    }
    return ['id' => $id, 'kind' => $kind, 'display_name' => $name];
}

function edu_mandate_remove_pending_uploads(mysqli $conn, ?string $owner = null, ?string $id = null): void
{
    $conn->begin_transaction();
    try {
        if ($owner !== null && $id !== null) {
            $stmt = $conn->prepare('SELECT owner, id, filename FROM edu_mandate_pending_uploads WHERE owner = ? AND id = ? FOR UPDATE');
            $stmt->execute([$owner, $id]);
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } else {
            $rows = $conn->query(
                'SELECT owner, id, filename FROM edu_mandate_pending_uploads
                 WHERE created_at < NOW() - INTERVAL 1 DAY ORDER BY created_at LIMIT 100 FOR UPDATE'
            )->fetch_all(MYSQLI_ASSOC);
        }
        $delete = $conn->prepare('DELETE FROM edu_mandate_pending_uploads WHERE owner = ? AND id = ?');
        foreach ($rows as $row) {
            $delete->execute([$row['owner'], $row['id']]);
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    foreach ($rows as $row) {
        $path = edu_mandate_document_path($row['filename']);
        if ($path !== null) {
            unlink($path);
        }
    }
}
