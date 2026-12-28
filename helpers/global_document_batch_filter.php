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
    $dateFilter = $filters['times'] === [] ? '' : ' AND f.uploaded_at >= ? AND f.uploaded_at < ?';
    $result = $conn->execute_query(
        "SELECT f.id, f.batch, f.uploaded_at, f.analysis, s.id AS student_id, s.application_id AS reference,
                s.first_name, s.middle_name, s.last_name, s.email
         FROM global_document_files f
         LEFT JOIN global_document_attachments a ON a.file_id = f.id
         LEFT JOIN student_applications s ON s.id = COALESCE(a.application_id, f.application_id)
         WHERE f.state <> 'split' {$dateFilter}
         ORDER BY f.uploaded_at DESC, f.id DESC",
        $filters['times']
    );

    $students = $batches = $unidentified = [];
    $search = preg_split('/\s+/u', pcvc_global_text($filters['student'], 150), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $search = array_values(array_filter(array_map('pcvc_global_name_key', $search), 'strlen'));
    while ($row = $result->fetch_assoc()) {
        $linked = $row['student_id'] !== null;
        $profile = $row;
        if (!$linked) {
            $analysis = json_decode((string)$row['analysis'], true);
            $profile = ($analysis['owner'] ?? '') === 'single' ? pcvc_global_profile((array)($analysis['profile'] ?? [])) : [];
        }
        $name = pcvc_global_full_name(pcvc_global_profile($profile));
        $email = strtolower(trim((string)($profile['email'] ?? '')));
        if ($name === '' && $email === '') {
            $unidentified[(int)$row['id']] = true;
            continue;
        }
        $nameKey = pcvc_global_sorted_name($profile);
        $reference = $linked ? (trim((string)$row['reference']) ?: 'MIS #' . $row['student_id']) : '';
        $haystack = pcvc_global_name_key($name . ' ' . $email . ' ' . $reference);
        foreach ($search as $word) {
            if (!str_contains($haystack, $word)) {
                continue 2;
            }
        }
        $key = $email !== '' && $nameKey !== '' ? $email . '|' . $nameKey
            : ($linked ? 'id:' . $row['student_id'] : 'review:' . ($nameKey ?: $email));
        $students[$key] ??= ['name' => $name ?: $email, 'email' => $email, 'files' => [], 'batches' => [], 'references' => [], 'pending' => []];
        $students[$key]['files'][(int)$row['id']] = true;
        $students[$key]['batches'][$row['batch']] ??= $row['uploaded_at'];
        if ($linked) {
            $students[$key]['references'][$reference] = true;
        } else {
            $students[$key]['pending'][(int)$row['id']] = true;
        }
        $batches[$row['batch']] = true;
    }

    return ['students' => array_values($students), 'batches' => array_keys($batches), 'unidentified' => count($unidentified)];
}
