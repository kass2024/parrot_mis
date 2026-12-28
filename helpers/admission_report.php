<?php
declare(strict_types=1);

require_once __DIR__ . '/role.php';
require_once __DIR__ . '/application_filters.php';
require_once __DIR__ . '/caq_status.php';

const PCVC_ADMISSION_SOURCES = [
    'student_applications' => 'University & College Admissions',
    'malta_applications' => 'Malta',
    'turkey_applications' => 'Turkey',
];

function pcvc_admission_report_role(string $role): bool
{
    return $role !== '' && !pcvc_is_agent_role($role) && stripos($role, 'university') === false;
}

function pcvc_admission_report_can_view(array $viewer): bool
{
    return $viewer['id'] > 0 && $viewer['account_type'] === 'personal' && $viewer['scope'] === 'all'
        && pcvc_admission_report_role($viewer['role'])
        && (!function_exists('pcvc_is_viewing_as_company') || !pcvc_is_viewing_as_company());
}

/** Return the inclusive start and exclusive end of the requested application months. */
function pcvc_admission_report_period(array $query): array
{
    $zone = new DateTimeZone('Africa/Nairobi');
    $current = (new DateTimeImmutable('now', $zone))->format('Y-m');
    $from = $query['from'] ?? $current;
    $to = $query['to'] ?? $from;
    if ($to === '') {
        $to = $from;
    }
    foreach ([$from, $to] as $month) {
        if (!is_string($month) || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month) || $month === '9999-12') {
            throw new InvalidArgumentException('Choose valid application months.');
        }
    }
    if ($from > $to) {
        throw new InvalidArgumentException('The last month must be the same as or later than the first.');
    }
    $first = new DateTimeImmutable($from . '-01', $zone);
    $last = new DateTimeImmutable($to . '-01', $zone);

    return [
        'from' => $from,
        'to' => $to,
        'start' => $first->format('Y-m-d'),
        'end' => $last->modify('+1 month')->format('Y-m-d'),
        'label' => $first->format('F Y') . ($from === $to ? '' : ' – ' . $last->format('F Y')),
    ];
}

function pcvc_admission_report_rows(mysqli $conn, array $period): array
{
    $sources = [
        'student_applications' => [
            'names' => 'a.first_name, a.last_name',
            'phone' => "TRIM(CONCAT_WS(' ', a.area_code, a.phone_number))",
            'date' => "CASE WHEN a.application_date >= '1000-01-01' THEN a.application_date ELSE a.created_at END",
            'destination' => 'a.destination',
            'university' => "COALESCE(NULLIF(choices.universities, ''), u.name, '')",
            'program' => "COALESCE(NULLIF(choices.programs, ''), NULLIF(TRIM(a.masters_program), ''),
                NULLIF(TRIM(a.bachelor_program), ''), NULLIF(TRIM(a.phd_program), ''), '')",
            'joins' => "
                LEFT JOIN universities u ON u.id = a.university_id
                LEFT JOIN (
                    SELECT sc.application_id,
                        GROUP_CONCAT(DISTINCT NULLIF(TRIM(su.name), '') ORDER BY su.name SEPARATOR ', ') AS universities,
                        GROUP_CONCAT(DISTINCT NULLIF(TRIM(p.program_name), '') ORDER BY p.program_name SEPARATOR ', ') AS programs
                    FROM application_study_choices sc
                    LEFT JOIN universities su ON su.id = sc.university_id
                    LEFT JOIN programs p ON p.id = sc.program_id
                    GROUP BY sc.application_id
                ) choices ON choices.application_id = a.id",
        ],
        'malta_applications' => [
            'names' => 'a.name AS first_name, a.surname AS last_name',
            'phone' => 'a.contact_number',
            'date' => 'a.created_at',
            'destination' => "'Malta'",
            'university' => "COALESCE(u.name, '')",
            'program' => 'a.degree_program',
            'joins' => 'LEFT JOIN universities u ON u.id = a.university_id',
        ],
        'turkey_applications' => [
            'names' => 'a.first_name, a.last_name',
            'phone' => 'a.mobile',
            'date' => 'a.submitted_at',
            'destination' => "'Turkey'",
            'university' => "COALESCE(u.name, '')",
            'program' => "''",
            'joins' => 'LEFT JOIN universities u ON u.id = a.university_id',
        ],
    ];
    $statusKeys = pcvc_application_status_priority();
    $statusLabels = pcvc_application_status_labels();
    $rows = [];
    foreach ($sources as $table => $source) {
        $exists = $conn->execute_query(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        )->fetch_all(MYSQLI_ASSOC);
        if (!$exists && $table !== 'student_applications') {
            continue;
        }
        $columns = array_flip(array_column($exists, 'COLUMN_NAME'));
        $flags = implode(', ', array_map(
            static fn (string $key): string => isset($columns[$key]) ? "a.`{$key}`" : "0 AS `{$key}`",
            $statusKeys
        ));
        $date = $source['date'];
        $result = $conn->execute_query(
            "SELECT a.id, {$source['names']}, a.email, {$source['phone']} AS phone,
                a.application_id AS reference_id, {$source['destination']} AS destination, {$source['university']} AS university,
                {$source['program']} AS program, DATE({$date}) AS applied_on, {$flags}
             FROM {$table} a {$source['joins']}
             WHERE ({$date}) >= ? AND ({$date}) < ?",
            [$period['start'], $period['end']]
        );
        while ($row = $result->fetch_assoc()) {
            $name = trim((string) $row['first_name'] . ' ' . (string) $row['last_name']);
            if ($name === '' && trim((string) $row['email']) === '') {
                continue;
            }
            if (pcvc_destination_is_canada((string) $row['destination'])) {
                $row['sevis_paid'] = 0;
            }
            $rows[] = $row + [
                'source' => $table,
                'name' => $name,
                'admitted' => (int) $row['admit'] === 1,
                'status_label' => $statusLabels[pcvc_application_effective_status($row) ?? ''] ?? 'No status',
            ];
        }
    }
    usort($rows, static fn (array $left, array $right): int =>
        strcmp($right['applied_on'], $left['applied_on']) ?: strcasecmp($left['name'], $right['name'])
        ?: strcmp($left['source'], $right['source']) ?: (int) $right['id'] <=> (int) $left['id']
    );
    return $rows;
}

function pcvc_admission_letter_directory(): string
{
    $private = PHP_OS_FAMILY === 'Windows' ? dirname(__DIR__, 3) . '/mis-private' : dirname(__DIR__, 2) . '/private';
    return getenv('MIS_ADMISSION_LETTER_DIR') ?: $private . '/admission-letters';
}

function pcvc_admission_letter_path(string $filename): ?string
{
    if (!preg_match('/^[a-f0-9]{32}\.pdf$/D', $filename)) {
        return null;
    }
    $path = pcvc_admission_letter_directory() . '/' . $filename;
    return is_file($path) && is_readable($path) && !is_link($path) ? $path : null;
}

function pcvc_admission_report_letter_groups(mysqli $conn, array $rows): array
{
    $sources = [];
    foreach ($rows as $row) {
        if ($row['admitted']) {
            $sources[$row['source']][] = (int) $row['id'];
        }
    }
    $groups = [];
    foreach ($sources as $source => $ids) {
        $in = implode(',', $ids);
        $result = $conn->execute_query(
            "SELECT id, application_id, university_name, storage_name, pcloud_file_id FROM applicant_admission_letters
             WHERE application_source = ? AND application_id IN ({$in}) ORDER BY id",
            [$source]
        );
        while ($letter = $result->fetch_assoc()) {
            if ($letter['pcloud_file_id'] !== null || pcvc_admission_letter_path($letter['storage_name']) !== null) {
                $groups[$source][$letter['application_id']][] = $letter;
            }
        }
    }
    return $groups;
}
