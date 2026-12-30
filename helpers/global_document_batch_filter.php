<?php
declare(strict_types=1);

require_once __DIR__ . '/global_document_attach.php';

/** Upload timestamps are stored in UTC. A single date selects that whole day. */
function pcvc_global_upload_filters(array $query): array
{
    $from = pcvc_global_text($query['from'] ?? '', 40);
    $to = pcvc_global_text($query['to'] ?? '', 40);
    $student = pcvc_global_text($query['student'] ?? '', 150);
    $from = $from !== '' ? $from : $to;
    $to = $to !== '' ? $to : $from;

    foreach ([$from, $to] as $date) {
        if ($date !== '' && (!preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) || $date === '9999-12-31')) {
            throw new DomainException('Choose valid upload dates.');
        }
    }
    if ($from > $to) {
        throw new DomainException('Through date must be on or after From date.');
    }

    $times = $from === '' ? [] : [
        $from . ' 00:00:00',
        (new DateTimeImmutable($to, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s'),
    ];
    return [
        'query' => array_filter(['from' => $from, 'to' => $to, 'student' => $student], 'strlen'),
        'student' => $student,
        'times' => $times,
    ];
}

function pcvc_global_upload_students(mysqli $conn, array $filters): array
{
    $uploadTime = 'COALESCE(parent.uploaded_at, f.uploaded_at)';
    $dateFilter = $filters['times'] === [] ? '' : " AND {$uploadTime} >= ? AND {$uploadTime} < ?";
    $result = $conn->execute_query(
        "SELECT f.id, f.batch, {$uploadTime} AS uploaded_at, f.analysis, f.state, f.original_name,
                f.document_key, f.upload_source,
                COALESCE(NULLIF(TRIM(f.uploaded_by_name), ''), NULLIF(TRIM(actor.full_name), ''),
                    NULLIF(TRIM(CONCAT_WS(' ', actor.first_name, actor.last_name)), ''), NULLIF(TRIM(actor.username), '')) AS uploaded_by_name,
                f.page_start, f.page_end,
                parent.original_name AS source_name, f.uploaded_at >= UTC_TIMESTAMP() - INTERVAL 10 MINUTE AS in_progress,
                s.id AS student_id, s.application_id AS reference, s.first_name, s.middle_name, s.last_name,
                s.email, s.phone_number, s.area_code, s.nationality, s.destination, s.incomplete_app, s.submitted,
                a.document_key AS placement_key, a.is_duplicate, a.created_application,
                a.attached_at, a.attached_by_name, a.attachment_method
         FROM global_document_files f
         LEFT JOIN global_document_files parent ON parent.id = f.source_file_id
         LEFT JOIN admins actor ON actor.id = f.uploaded_by_admin_id
         LEFT JOIN global_document_attachments a ON a.file_id = f.id
         LEFT JOIN student_applications s ON s.id = COALESCE(a.application_id, f.application_id)
         WHERE f.state <> 'split' {$dateFilter}
         ORDER BY {$uploadTime} DESC, f.id DESC, s.id",
        $filters['times']
    );

    $students = $documents = $unidentified = [];
    while ($row = $result->fetch_assoc()) {
        $id = (int)$row['id'];
        $analysis = json_decode((string)$row['analysis'], true) ?: [];
        $documents[$id] ??= pcvc_global_document_status($row) + [
            'batch' => $row['batch'], 'uploaded_at' => $row['uploaded_at'],
            'uploaded_by' => pcvc_global_uploaded_by($row), 'source_name' => $row['source_name'],
            'page_start' => $row['page_start'], 'page_end' => $row['page_end'], 'placements' => [],
            'multiple_owners' => ($analysis['owner'] ?? '') === 'multiple',
        ];
        $linked = $row['student_id'] !== null;
        $profile = $linked ? $row : (($analysis['owner'] ?? '') === 'single'
            ? pcvc_global_profile((array)($analysis['profile'] ?? [])) : []);
        $name = pcvc_global_text(pcvc_global_full_name($profile), 305);
        $email = mb_strtolower(pcvc_global_text($profile['email'] ?? '', 254));
        $phone = pcvc_global_text($profile['phone_number'] ?? '', 40);
        $area = pcvc_global_text($profile['area_code'] ?? '', 12);
        if ($phone !== '' && $area !== '' && !str_starts_with($phone, '+') && !str_starts_with($phone, '00')) {
            $phone = $area . ' ' . $phone;
        }
        $phoneKey = preg_replace('/\D/', '', $phone);
        if (!$linked && $name === '' && $email === '' && $phoneKey === '') {
            $unidentified[$id] = true;
            continue;
        }
        $nameKey = pcvc_global_sorted_name($profile);
        $reference = $linked ? (trim((string)$row['reference']) ?: 'MIS #' . $row['student_id']) : '';
        $key = $email !== '' && $nameKey !== '' ? $email . '|' . $nameKey
            : ($linked ? 'id:' . $row['student_id'] : 'review:' . ($nameKey ?: $email ?: $phoneKey) . '|' . $phoneKey);
        $student = &$students[$key];
        $student ??= ['name' => $name ?: 'Name unavailable', 'aliases' => [], 'emails' => [], 'phones' => [],
            'nationalities' => [], 'files' => [], 'applications' => [], 'pending' => []];
        $student['files'][$id] = true;
        $student['aliases'][$name] = true;
        if ($email !== '') {
            $student['emails'][$email] = true;
        }
        if ($phoneKey !== '') {
            $student['phones'][$phoneKey] ??= $phone;
        }
        $nationality = pcvc_global_text($profile['nationality'] ?? '', 100);
        if ($nationality !== '') {
            $student['nationalities'][$nationality] = true;
        }
        if ($linked) {
            $appId = (int)$row['student_id'];
            if (!$student['applications'] && $name !== '') {
                $student['name'] = $name;
            }
            $student['applications'][$appId] ??= [
                'reference' => $reference, 'destination' => $row['destination'],
                'status' => $row['incomplete_app'] ? 'Incomplete' : ($row['submitted'] ? 'Submitted' : ''),
            ];
            $documents[$id]['placements'][$appId] = [
                'reference' => $reference,
                'type' => pcvc_app_document_type((string)$row['placement_key'])['label'] ?? $documents[$id]['type'],
                'duplicate' => (bool)($row['is_duplicate'] ?? ($row['state'] === 'duplicate')),
                'created' => (bool)$row['created_application'], 'filed_at' => $row['attached_at'],
                'filed_by' => $row['attached_at'] !== null ? pcvc_global_filed_by($row) : '',
            ];
        } else {
            $student['pending'][$id] = true;
        }
        unset($student);
    }

    $search = preg_split('/\s+/u', $filters['student'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $search = array_values(array_filter(array_map('pcvc_global_name_key', $search), 'strlen'));
    if ($search) {
        $unidentified = [];
        foreach ($students as $key => $student) {
            $haystack = pcvc_global_name_key(implode(' ', [
                ...array_keys($student['aliases']), ...array_keys($student['emails']),
                ...array_values($student['phones']), ...array_column($student['applications'], 'reference'),
            ]));
            foreach ($search as $word) {
                if (!str_contains($haystack, $word)) {
                    unset($students[$key]);
                    break;
                }
            }
        }
        $matchingIds = [];
        foreach ($students as $student) {
            $matchingIds += $student['files'];
        }
        $documents = array_intersect_key($documents, $matchingIds);
    } elseif ($filters['student'] !== '') {
        $students = $documents = $unidentified = [];
    }

    $batches = $uploaders = [];
    $pending = 0;
    foreach ($documents as $doc) {
        $batch = $doc['batch'];
        $batches[$batch] ??= ['batch' => $batch, 'latest' => $doc['uploaded_at'], 'total' => 0, 'pending' => 0];
        ++$batches[$batch]['total'];
        if (in_array($doc['state'], ['processing', 'ready', 'review'], true) || !$doc['placements']) {
            ++$pending;
            ++$batches[$batch]['pending'];
        }
        $uploaders[$batch][$doc['uploaded_by']] = true;
    }
    foreach ($batches as $batch => $item) {
        $batches[$batch]['uploaders'] = implode(', ', array_keys($uploaders[$batch]));
    }

    return ['students' => array_values($students), 'documents' => $documents,
        'batches' => array_values($batches), 'unidentified' => $unidentified, 'pending' => $pending];
}

/** Repeat contact columns on each document row so a page can be read independently. */
function pcvc_global_upload_rows(array $report, array $students, bool $includeUnidentified): iterable
{
    foreach ($students as $student) {
        foreach ($student['files'] as $id => $_) {
            yield [$student, $report['documents'][$id]];
        }
    }
    if ($includeUnidentified) {
        foreach ($report['unidentified'] as $id => $_) {
            yield [null, $report['documents'][$id]];
        }
    }
}

function pcvc_global_upload_status_label(array $document): string
{
    return match ($document['state']) {
        'attached' => $document['placements'] ? 'Attached' : 'Application link unavailable',
        'duplicate' => $document['placements'] ? 'Already on file' : 'Application link unavailable',
        'processing' => 'Analyzing',
        'ready' => 'Awaiting attachment',
        'review' => 'Saved in Other documents · Needs review',
        default => 'Pending',
    };
}
