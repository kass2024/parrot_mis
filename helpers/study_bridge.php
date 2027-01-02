<?php
declare(strict_types=1);

/**
 * StudyBridge China partner API (https://www.studybridgechina.uk/developers).
 *
 * The key lives in .env (STUDYBRIDGE_KEY) and never reaches the browser.
 * There is no test mode: everything in sb_pay() spends real wallet money.
 */

require_once __DIR__ . '/env_load.php';
require_once __DIR__ . '/secure_file.php';
require_once __DIR__ . '/admission_report.php';
require_once __DIR__ . '/application_documents_admin.php';

const SB_MAX_FILE = 5 * 1024 * 1024;
const SB_MIME = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const SB_CATALOG = ['scholarship' => 'scholarships', 'program' => 'programs', 'university' => 'universities'];
const SB_STATUSES = ['SUBMITTED', 'IN_REVIEW', 'PRE_ADMISSION', 'APPROVED', 'REJECTED'];
/** fee key => [label, API action] */
const SB_FEES = [
    'serviceFee' => ['Service fee', 'pay-service-fee'],
    'deposit' => ['University deposit', 'pay-deposit'],
    'registrationFee' => ['Registration fee', 'pay-registration-fee'],
    'examFee' => ['University exam fee', 'pay-exam-fee'],
    'adminFee' => ['Application fee asked by StudyBridge', 'pay-admin-fee'],
];

final class StudyBridgeError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly array $body = [])
    {
        parent::__construct($message, $status);
    }
}

function sb_env(string $key): string
{
    xander_load_env_file();
    $value = trim((string) getenv($key));
    return $value !== '' ? $value : trim(xander_env_get_from_dotenv_file($key));
}

/** @return array{0:int,1:string,2:string} status, body, content type. Status 0 means no answer. */
function sb_http(string $method, string $path, array|null $json = null, ?CURLFile $file = null, int $timeout = 30): array
{
    $key = sb_env('STUDYBRIDGE_KEY');
    if ($key === '') {
        throw new StudyBridgeError('The StudyBridge key is missing. Add STUDYBRIDGE_KEY to the server .env file.');
    }
    $base = rtrim(sb_env('STUDYBRIDGE_API_BASE') ?: 'https://api.studybridgechina.uk/api/partner/v1', '/');
    $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    $curl = curl_init($base . $path);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
    ];
    if ($file !== null) {
        $options[CURLOPT_POSTFIELDS] = ['file' => $file];
    } elseif ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POSTFIELDS] = json_encode($json ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    if ($body === false) {
        error_log('StudyBridge ' . $method . ' ' . strtok($path, '?') . ' got no answer: ' . curl_error($curl));
        return [0, '', ''];
    }
    return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) $body, (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE)];
}

function sb_call(string $method, string $path, array|null $json = null, ?CURLFile $file = null, int $timeout = 30): array
{
    [$status, $body] = sb_http($method, $path, $json, $file, $timeout);
    $data = json_decode($body, true);
    if ($status >= 200 && $status < 300) {
        if (!is_array($data) && trim($body) !== '') {
            throw new StudyBridgeError('StudyBridge sent an answer the MIS could not read.');
        }
        return $data ?? [];
    }
    $data = is_array($data) ? $data : [];
    $detail = is_string($data['error'] ?? null) ? $data['error'] : '';
    $hint = match ($status) {
        0 => 'StudyBridge did not answer. Check the connection and try again.',
        401 => 'StudyBridge refused the key (missing, wrong or replaced).',
        402 => 'The StudyBridge wallet balance is too low. Top up on their site, then retry.',
        413 => 'The file is larger than 5 MB.',
        415 => 'StudyBridge accepts only PDF, JPEG, PNG or WEBP files.',
        429 => 'StudyBridge limit reached (120 calls per minute, or a daily limit). Wait and try again.',
        503 => 'StudyBridge has paused its partner API. Try again later.',
        default => $detail === '' ? 'StudyBridge returned error ' . $status . '.' : '',
    };
    throw new StudyBridgeError(trim($hint . ($detail !== '' ? ' ' . $detail : '')), $status, $data);
}

/** Rows of a list answer: {data:[...]} as on their site, or a bare / differently named list. */
function sb_rows(array $json, string ...$names): array
{
    foreach ([...$names, 'data', 'items', 'results'] as $name) {
        if (isset($json[$name]) && is_array($json[$name])) {
            return array_is_list($json[$name]) ? array_values(array_filter($json[$name], 'is_array')) : sb_rows($json[$name], ...$names);
        }
    }
    return array_is_list($json) ? array_values(array_filter($json, 'is_array')) : [];
}

function sb_total(array $json): ?int
{
    foreach ([$json['meta']['total'] ?? null, $json['pagination']['total'] ?? null, $json['total'] ?? null] as $total) {
        if (is_numeric($total)) {
            return (int) $total;
        }
    }
    return null;
}

/** Every page of a list. Identical pages mean the endpoint ignores ?page. */
function sb_all(string $path, string ...$names): array
{
    $all = [];
    $previous = null;
    for ($page = 1; $page <= 100; $page++) {
        $json = sb_call('GET', $path . '?' . http_build_query(['page' => $page, 'limit' => 100]));
        $rows = sb_rows($json, ...$names);
        $first = (string) ($rows[0]['id'] ?? '');
        if ($rows === [] || $first === $previous) {
            break;
        }
        $previous = $first;
        array_push($all, ...$rows);
        $total = sb_total($json);
        if ($total !== null ? count($all) >= $total : count($rows) < 100) {
            break;
        }
    }
    return $all;
}

function sb_str(mixed $value, int $max = 255): string
{
    if (is_array($value)) {
        $value = $value['name'] ?? $value['label'] ?? $value['title'] ?? '';
    }
    return is_scalar($value) ? mb_substr(trim((string) $value), 0, $max) : '';
}

function sb_date(mixed $value): ?string
{
    return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ? "$m[1]-$m[2]-$m[3]" : null;
}

/** ISO time to UTC DATETIME(3). */
function sb_time(mixed $value): ?string
{
    if (!is_string($value) || $value === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    } catch (Exception) {
        return null;
    }
}

function sb_json(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function sb_id(mixed $value): string
{
    $id = is_scalar($value) ? (string) $value : '';
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) {
        throw new InvalidArgumentException('Unknown StudyBridge record.');
    }
    return $id;
}

function sb_state(mysqli $conn, string $name): mixed
{
    $row = $conn->execute_query('SELECT value FROM study_bridge_state WHERE name = ?', [$name])->fetch_row();
    return $row ? json_decode($row[0], true) : null;
}

function sb_state_set(mysqli $conn, string $name, mixed $value): void
{
    $conn->execute_query(
        'INSERT INTO study_bridge_state (name, value, updated_at) VALUES (?, ?, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
        [$name, sb_json($value)]
    );
}

/* ---------------------------------------------------------------- Catalogue */

function sb_store_offer(mysqli $conn, string $kind, array $offer, string $run): void
{
    $id = sb_id($offer['id'] ?? null);
    $isProgram = $kind === 'program';
    $number = static fn (mixed $v): ?float => is_numeric($v) ? (float) $v : null; // 0 means free, null means not given
    $closed = !empty($offer['applicationsClosed']) || !empty($offer['suspendedAt']) || ($offer['active'] ?? true) === false;
    $title = $kind === 'university'
        ? sb_str($offer['name'] ?? $offer['nameEn'] ?? $offer['title'] ?? '')
        : sb_str($offer['programName'] ?? $offer['name'] ?? $offer['title'] ?? '');
    $conn->execute_query(
        'REPLACE INTO study_bridge_offers (kind, remote_id, code, title, university, city, province, degree, language, field, intake,
            coverage_type, deadline, tuition_original, tuition_after, currency, is_hot, is_open, payload, sync_run, synced_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
        [
            $kind, $id, sb_str($offer['code'] ?? '', 64), $title,
            !empty($offer['universityHidden']) ? '' : sb_str($offer['university'] ?? $offer['universityName'] ?? ''),
            sb_str($offer['city'] ?? '', 120), sb_str($offer['province'] ?? '', 120), sb_str($offer['degree'] ?? '', 80),
            sb_str($offer['language'] ?? '', 80), sb_str($offer['field'] ?? '', 120), sb_str($offer['intake'] ?? '', 80),
            sb_str($offer['isspType'] ?? '', 20),
            sb_date($offer['applicationDeadline'] ?? null) ?? sb_date($offer['details']['deadline'] ?? null),
            $number($isProgram ? ($offer['tuition'] ?? $offer['originalTuition'] ?? null) : ($offer['originalTuition'] ?? null)),
            $number($isProgram ? ($offer['tuition'] ?? $offer['originalTuition'] ?? null) : ($offer['tuitionAfterScholarship'] ?? null)),
            sb_str($offer['tuitionCurrency'] ?? '', 8) ?: 'CNY', (int) !empty($offer['isHot']), (int) !$closed, sb_json($offer), $run,
        ]
    );
}

/**
 * Save one catalogue page. Page 1 starts a run; the last page drops offers StudyBridge no longer lists.
 * @return array{run:string,done:bool,saved:int,total:?int}
 */
function sb_sync_catalog_page(mysqli $conn, string $kind, int $page, string $run = ''): array
{
    if (!isset(SB_CATALOG[$kind]) || $page < 1 || $page > 500) {
        throw new InvalidArgumentException('Unknown catalogue.');
    }
    if ($page === 1) {
        $run = bin2hex(random_bytes(8));
        sb_state_set($conn, 'run_' . $kind, ['run' => $run, 'saved' => 0]);
    }
    $state = sb_state($conn, 'run_' . $kind);
    if ($run === '' || ($state['run'] ?? '') !== $run) {
        throw new InvalidArgumentException('A newer catalogue update has started.');
    }
    $json = sb_call('GET', '/' . SB_CATALOG[$kind] . '?' . http_build_query(['page' => $page, 'limit' => 100]));
    $rows = sb_rows($json);
    $conn->begin_transaction();
    try {
        foreach ($rows as $row) {
            sb_store_offer($conn, $kind, $row, $run);
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    $total = sb_total($json);
    $saved = (int) $state['saved'] + count($rows);
    $done = $rows === [] || ($total !== null ? $saved >= $total : count($rows) < 100);
    sb_state_set($conn, 'run_' . $kind, ['run' => $run, 'saved' => $saved]);
    if ($done) {
        // An empty or short answer must not wipe a good catalogue.
        if ($saved > 0 && ($total === null || $saved >= $total)) {
            $conn->execute_query('DELETE FROM study_bridge_offers WHERE kind = ? AND sync_run <> ?', [$kind, $run]);
            sb_state_set($conn, 'catalog_' . $kind, ['at' => gmdate('c'), 'count' => $saved]);
        } elseif ($saved > 0 || $total > 0) {
            throw new StudyBridgeError('The ' . SB_CATALOG[$kind] . ' list ended early (' . $saved . ' of ' . $total . '). Older offers were kept.');
        } else {
            sb_state_set($conn, 'catalog_' . $kind, ['at' => gmdate('c'), 'count' => 0]);
        }
    }
    return ['run' => $run, 'done' => $done, 'saved' => $saved, 'total' => $total];
}

/** What this agency pays StudyBridge for an offer. Staff only, never for students. */
function sb_agency_prices(array $offer): array
{
    $out = [];
    foreach ($offer['details']['prices'] ?? [] as $price) {
        if (in_array($price['key'] ?? '', ['applicationFee', 'serviceFee'], true)) {
            $out[$price['key']] = sb_str($price['text'] ?? (($price['amount'] ?? '') . ' ' . ($price['currency'] ?? '')));
        }
    }
    return $out;
}

/* ---------------------------------------------------------------- Tracking */

function sb_application_from_ref(mixed $ref): ?int
{
    return is_string($ref) && preg_match('/^MIS-(\d{1,9})$/D', $ref, $m) ? (int) $m[1] : null;
}

function sb_store_student(mysqli $conn, array $student, ?int $applicationId = null, ?int $adminId = null): string
{
    $id = sb_id($student['id'] ?? null);
    $applicationId ??= sb_application_from_ref($student['externalRef'] ?? null);
    if ($applicationId !== null) {
        $taken = $conn->execute_query(
            'SELECT 1 FROM study_bridge_students WHERE application_id = ? AND remote_id <> ?', [$applicationId, $id]
        )->fetch_row();
        $exists = $conn->execute_query('SELECT 1 FROM student_applications WHERE id = ?', [$applicationId])->fetch_row();
        if ($taken || !$exists) {
            $applicationId = null;
        }
    }
    $conn->execute_query(
        'INSERT INTO study_bridge_students (remote_id, application_id, full_name, nationality, date_of_birth, email, passport_no,
            payload, sent_by_admin_id, created_at, synced_at)
         VALUES (?,?,?,?,?,?,?,?,?,COALESCE(?, UTC_TIMESTAMP()),UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE application_id = COALESCE(application_id, VALUES(application_id)), full_name = VALUES(full_name),
            nationality = VALUES(nationality), date_of_birth = VALUES(date_of_birth), email = VALUES(email),
            passport_no = VALUES(passport_no), payload = VALUES(payload),
            sent_by_admin_id = COALESCE(VALUES(sent_by_admin_id), sent_by_admin_id), synced_at = VALUES(synced_at)',
        [
            $id, $applicationId, sb_str($student['fullName'] ?? $student['name'] ?? ''), sb_str($student['nationality'] ?? '', 120),
            sb_date($student['dateOfBirth'] ?? null), sb_str($student['email'] ?? '', 190), sb_str($student['passportNo'] ?? '', 80),
            sb_json($student), $adminId, sb_time($student['createdAt'] ?? null),
        ]
    );
    return $id;
}

/** Fees due according to an application, or null when the answer does not say. */
function sb_due_fees(array $application): ?array
{
    $known = false;
    $due = [];
    foreach (['feesDue', 'fees', 'dueFees'] as $container) {
        if (!is_array($application[$container] ?? null)) {
            continue;
        }
        $known = true;
        foreach ($application[$container] as $key => $fee) {
            $name = is_int($key) ? sb_str(is_array($fee) ? ($fee['key'] ?? $fee['type'] ?? $fee['name'] ?? '') : $fee) : $key;
            $state = is_array($fee) ? strtoupper(sb_str($fee['status'] ?? '')) : '';
            if (!isset(SB_FEES[$name]) || $fee === null || $fee === false || $fee === 0 || in_array($state, ['PAID', 'NOT_DUE', 'WAIVED'], true)
                || (is_array($fee) && (($fee['due'] ?? true) === false || !empty($fee['paid']) || !empty($fee['paidAt'])))) {
                continue;
            }
            $amount = is_array($fee) ? ($fee['amount'] ?? $fee['due'] ?? null) : $fee;
            $due[$name] = is_numeric($amount) ? $amount + 0 : null;
        }
    }
    foreach (SB_FEES as $name => $_) {
        $status = $application[$name . 'Status'] ?? null;
        if (is_string($status)) {
            $known = true;
            if (in_array(strtoupper($status), ['DUE', 'PENDING', 'UNPAID', 'OVERDUE'], true)) {
                $amount = $application[$name . 'Amount'] ?? $application[$name] ?? null;
                $due[$name] = $due[$name] ?? (is_numeric($amount) ? $amount + 0 : null);
            } else {
                unset($due[$name]);
            }
        }
    }
    return $known ? $due : null;
}

function sb_store_application(mysqli $conn, array $application): string
{
    $id = sb_id($application['id'] ?? $application['applicationId'] ?? null);
    $kind = '';
    $offer = is_array($application['offer'] ?? null) ? $application['offer'] : [];
    foreach (['scholarship', 'program'] as $name) {
        if (is_array($application[$name] ?? null)) {
            $kind = $name;
            $offer = $application[$name];
        } elseif (!empty($application[$name . 'Id'])) {
            $kind = $name;
            $offer += ['id' => $application[$name . 'Id']];
        }
    }
    $student = is_array($application['student'] ?? null) ? $application['student'] : [];
    $documents = $application['documentsIssued'] ?? $application['issuedDocuments'] ?? $application['admissionLetterUrl'] ?? $application['jw202Url'] ?? null;
    $due = sb_due_fees($application);
    $conn->execute_query(
        "INSERT INTO study_bridge_applications (remote_id, student_id, status, status_at, offer_kind, offer_id, offer_title, student_name,
            documents_ready, payload, applied_at, synced_at)
         VALUES (?,?,?,UTC_TIMESTAMP(3),?,?,?,?,?,?,?,UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE status = VALUES(status), status_at = VALUES(status_at),
            student_id = IF(VALUES(student_id) = '', student_id, VALUES(student_id)),
            offer_kind = IF(VALUES(offer_kind) = '', offer_kind, VALUES(offer_kind)),
            offer_id = IF(VALUES(offer_id) = '', offer_id, VALUES(offer_id)),
            offer_title = IF(VALUES(offer_title) = '', offer_title, VALUES(offer_title)),
            student_name = IF(VALUES(student_name) = '', student_name, VALUES(student_name)),
            documents_ready = GREATEST(documents_ready, VALUES(documents_ready)), payload = VALUES(payload),
            applied_at = COALESCE(VALUES(applied_at), applied_at), synced_at = VALUES(synced_at)",
        [
            $id, sb_str($application['studentId'] ?? $student['id'] ?? '', 64), strtoupper(sb_str($application['status'] ?? 'SUBMITTED', 40)),
            $kind ?: sb_str($offer['kind'] ?? '', 20), sb_str($offer['id'] ?? '', 64), sb_str($offer['programName'] ?? $offer['name'] ?? ''),
            sb_str($student['fullName'] ?? $application['studentName'] ?? ''), (int) !empty($documents), sb_json($application),
            sb_time($application['createdAt'] ?? null),
        ]
    );
    // A fresh answer that names its fees replaces what an older alert said.
    if ($due !== null) {
        $conn->execute_query('UPDATE study_bridge_applications SET alert_fees = NULL WHERE remote_id = ?', [$id]);
    }
    return $id;
}

/** Fees to pay on a stored application row: the application itself first, then the last fee alert. */
function sb_row_fees(array $row): array
{
    return sb_due_fees(json_decode($row['payload'], true) ?: [])
        ?? sb_due_fees(['fees' => json_decode((string) $row['alert_fees'], true) ?: []]) ?? [];
}

/** Refresh students, applications and wallets. One failing part does not hide the others. */
function sb_sync_tracking(mysqli $conn): array
{
    $errors = [];
    $parts = [
        'students' => static function () use ($conn): void {
            foreach (sb_all('/students', 'students') as $row) {
                sb_store_student($conn, $row);
            }
        },
        'applications' => static function () use ($conn): void {
            foreach (sb_all('/applications', 'applications') as $row) {
                sb_store_application($conn, $row);
            }
        },
        'wallet' => static fn () => sb_state_set($conn, 'wallet', sb_call('GET', '/wallet/balance')),
    ];
    foreach ($parts as $name => $part) {
        try {
            $part();
        } catch (StudyBridgeError $error) {
            $errors[$name] = $error->getMessage();
            if (in_array($error->status, [0, 401, 403, 429, 503], true)) {
                break; // the other calls would fail the same way
            }
        }
    }
    sb_state_set($conn, 'tracking', ['at' => gmdate('c'), 'errors' => $errors]);
    return $errors;
}

/** Wallet amounts in CNY, or null when unknown. */
function sb_wallet(mysqli $conn): array
{
    $wallet = sb_state($conn, 'wallet') ?? [];
    $wallet = is_array($wallet['data'] ?? null) ? $wallet['data'] : $wallet;
    $read = static function (mixed $value): ?float {
        $value = is_array($value) ? ($value['balance'] ?? $value['amount'] ?? null) : $value;
        return is_numeric($value) ? (float) $value : null;
    };
    return ['appFee' => $read($wallet['appFee'] ?? null), 'otherFee' => $read($wallet['otherFee'] ?? null)];
}

/* ---------------------------------------------------------------- Students and files */

/** Country name for the free-text, demonym or country-id values stored in MIS. */
function sb_nationality(mysqli $conn, mixed $value): string
{
    $value = trim((string) $value);
    if (ctype_digit($value)) {
        $row = $conn->execute_query('SELECT name FROM countries WHERE id = ?', [(int) $value])->fetch_row();
        return trim((string) ($row[0] ?? ''));
    }
    $demonyms = [
        'rwandan' => 'Rwanda', 'rwandese' => 'Rwanda', 'rwandaise' => 'Rwanda', 'rwandais' => 'Rwanda', 'burundian' => 'Burundi', 'burundaise' => 'Burundi',
        'burundais' => 'Burundi', 'nigerian' => 'Nigeria', 'ghanaian' => 'Ghana', 'ugandan' => 'Uganda', 'kenyan' => 'Kenya',
        'malawian' => 'Malawi', 'tanzanian' => 'Tanzania', 'congolese' => 'DR Congo', 'congolaise' => 'DR Congo', 'cameroonian' => 'Cameroon',
        'zambian' => 'Zambia', 'zimbabwean' => 'Zimbabwe', 'ethiopian' => 'Ethiopia', 'senegalese' => 'Senegal', 'chinese' => 'China',
        'south sudanese' => 'South Sudan', 'sudanese' => 'Sudan', 'canadian' => 'Canada', 'american' => 'United States', 'indian' => 'India',
    ];
    return $demonyms[mb_strtolower($value)] ?? mb_convert_case(mb_strtolower($value), MB_CASE_TITLE);
}

/** StudyBridge fields prefilled from a student application; staff check them before sending. */
function sb_student_draft(mysqli $conn, array $app): array
{
    $gender = mb_strtolower(trim((string) $app['gender']));
    $dob = sb_date((string) $app['dob']);
    return [
        'fullName' => trim(preg_replace('/\s+/', ' ', implode(' ', [$app['first_name'], $app['middle_name'], $app['last_name']]))),
        'nationality' => sb_nationality($conn, $app['nationality'] ?: $app['country_of_birth']),
        'dateOfBirth' => $dob ?? '',
        'gender' => match (true) {
            in_array($gender, ['male', 'homme', 'm'], true) => 'Male', in_array($gender, ['female', 'femme', 'f'], true) => 'Female', default => '',
        },
        'email' => trim((string) $app['email']),
        'phone' => trim($app['area_code'] . ' ' . $app['phone_number']),
        'passportNo' => trim((string) $app['passport_number']),
        'notes' => '',
    ];
}

function sb_validate_student(array $input): array
{
    $student = [];
    foreach (['fullName' => 255, 'nationality' => 120, 'dateOfBirth' => 10, 'gender' => 10, 'email' => 190, 'phone' => 40, 'passportNo' => 80, 'notes' => 2000] as $key => $max) {
        $student[$key] = sb_str($input[$key] ?? '', $max);
    }
    if (mb_strlen($student['fullName']) < 3 || $student['nationality'] === '') {
        throw new InvalidArgumentException('Enter the full name and nationality.');
    }
    if (sb_date($student['dateOfBirth']) !== $student['dateOfBirth'] || $student['dateOfBirth'] < '1940-01-01' || $student['dateOfBirth'] > gmdate('Y-m-d', time() - 10 * 31557600)) {
        throw new InvalidArgumentException('Enter a valid date of birth.');
    }
    if (!in_array($student['gender'], ['Male', 'Female'], true)) {
        throw new InvalidArgumentException('Choose the gender.');
    }
    if ($student['email'] !== '' && !filter_var($student['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address, or leave it empty.');
    }
    return array_filter($student, static fn (string $v): bool => $v !== '');
}

/** Create the student on StudyBridge, or update the one already linked. Never creates a second copy. */
function sb_send_student(mysqli $conn, int $applicationId, array $input, int $adminId): array
{
    $body = sb_validate_student($input) + ['externalRef' => 'MIS-' . $applicationId];
    $lock = 'sb_student_' . $applicationId;
    if (!$conn->execute_query('SELECT GET_LOCK(?, 1)', [$lock])->fetch_row()[0]) {
        throw new InvalidArgumentException('This student is already being sent.');
    }
    try {
        $find = static fn (): ?string => $conn->execute_query(
            'SELECT remote_id FROM study_bridge_students WHERE application_id = ?', [$applicationId]
        )->fetch_row()[0] ?? null;
        $remoteId = $find();
        if ($remoteId === null) {
            // A lost answer or an entry made on their site may mean the student is already there.
            foreach (sb_all('/students', 'students') as $row) {
                sb_store_student($conn, $row);
            }
            $remoteId = $find();
            if ($remoteId === null) {
                $same = $conn->execute_query(
                    "SELECT remote_id FROM study_bridge_students WHERE application_id IS NULL
                     AND ((passport_no <> '' AND passport_no = ?) OR (full_name = ? AND date_of_birth = ?)) LIMIT 1",
                    [$body['passportNo'] ?? '', $body['fullName'], $body['dateOfBirth']]
                )->fetch_row();
                $remoteId = $same[0] ?? null;
            }
        }
        $created = $remoteId === null;
        $answer = $created ? sb_call('POST', '/students', $body) : sb_call('PATCH', '/students/' . rawurlencode($remoteId), $body);
        $answer = is_array($answer['student'] ?? null) ? $answer['student'] : (is_array($answer['data'] ?? null) ? $answer['data'] : $answer);
        $student = array_merge($body, array_filter($answer, static fn (mixed $v): bool => $v !== null));
        $student['id'] = $answer['id'] ?? $remoteId;
        return ['id' => sb_store_student($conn, $student, $applicationId, $adminId), 'created' => $created];
    } finally {
        $conn->execute_query('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Keep a checked student in the MIS until StudyBridge can take them (key not active yet, network down, limit reached). */
function sb_queue_save(mysqli $conn, int $applicationId, array $draft, int $adminId, string $message): void
{
    $student = sb_validate_student($draft);
    $conn->execute_query(
        "INSERT INTO study_bridge_student_queue (application_id, draft, status, message, requested_by, created_at, updated_at)
         VALUES (?, ?, 'pending', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE draft = VALUES(draft), status = 'pending', message = VALUES(message),
            requested_by = VALUES(requested_by), updated_at = UTC_TIMESTAMP()",
        [$applicationId, sb_json($student), mb_substr($message, 0, 500), $adminId ?: null]
    );
}

function sb_queue_clear(mysqli $conn, int $applicationId, ?string $remoteId = null): void
{
    $conn->execute_query(
        'UPDATE study_bridge_student_queue SET status = ?, remote_id = COALESCE(?, remote_id), message = ?, updated_at = UTC_TIMESTAMP() WHERE application_id = ?',
        ['sent', $remoteId, '', $applicationId]
    );
}

/** Send the waiting students in order. Stops at the first connection/key/limit failure so we do not hammer StudyBridge. */
function sb_flush_student_queue(mysqli $conn): array
{
    $sent = 0;
    $errors = [];
    $rows = $conn->query(
        "SELECT application_id, draft, requested_by FROM study_bridge_student_queue WHERE status = 'pending' ORDER BY updated_at, application_id LIMIT 50"
    )->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as $row) {
        $applicationId = (int) $row['application_id'];
        try {
            $draft = json_decode((string) $row['draft'], true);
            if (!is_array($draft)) {
                throw new InvalidArgumentException('The saved student details are unreadable.');
            }
            $result = sb_send_student($conn, $applicationId, $draft, (int) ($row['requested_by'] ?? 0));
            sb_queue_clear($conn, $applicationId, (string) $result['id']);
            $sent++;
        } catch (StudyBridgeError $error) {
            $errors[] = $error->getMessage();
            $conn->execute_query(
                'UPDATE study_bridge_student_queue SET message = ?, updated_at = UTC_TIMESTAMP() WHERE application_id = ?',
                [mb_substr($error->getMessage(), 0, 500), $applicationId]
            );
            if (in_array($error->status, [0, 401, 403, 429, 503], true)) {
                break;
            }
        } catch (InvalidArgumentException $error) {
            $errors[] = $error->getMessage();
            $conn->execute_query(
                'UPDATE study_bridge_student_queue SET message = ?, updated_at = UTC_TIMESTAMP() WHERE application_id = ?',
                [mb_substr($error->getMessage(), 0, 500), $applicationId]
            );
        }
    }
    return ['sent' => $sent, 'errors' => $errors];
}

/** Document sections asked by StudyBridge: list of {key,label,required}. Cached for a day. */
function sb_doc_sections(mysqli $conn): array
{
    $cached = sb_state($conn, 'doc_sections');
    if (is_array($cached) && ($cached['at'] ?? 0) > time() - 86400 && $cached['rows']) {
        return $cached['rows'];
    }
    $json = sb_call('GET', '/student-docs/config');
    $source = $json['sections'] ?? $json['categories'] ?? $json['data'] ?? $json;
    $rows = [];
    foreach (is_array($source) ? $source : [] as $key => $section) {
        $name = sb_str(is_array($section) ? ($section['key'] ?? $section['id'] ?? (is_string($key) ? $key : '')) : (is_string($key) ? $key : $section), 100);
        if ($name === '') {
            continue;
        }
        $rows[] = [
            'key' => $name,
            'label' => sb_str(is_array($section) ? ($section['label'] ?? $section['title'] ?? $section['name'] ?? $name) : $section) ?: $name,
            'required' => is_array($section) && !empty($section['required']),
        ];
    }
    if ($rows !== []) {
        sb_state_set($conn, 'doc_sections', ['at' => time(), 'rows' => $rows]);
    }
    return $rows;
}

/** Best StudyBridge section for an MIS document type, or '' so staff choose. */
function sb_guess_section(string $misKey, array $sections): string
{
    $patterns = [
        'passport' => '/passport(?!.*photo)/', 'birth_certificate' => '/birth/', 'cv_resume' => '/\bcv\b|resume|curriculum/',
        'personal_statement' => '/statement|study.?plan|motivation|\bsop\b/', 'recommendation_letters' => '/recommend|reference/',
        'english_certificate' => '/english|language/', 'high_school_degree' => '/high.?school|secondary|diploma|degree|certificate/',
        'advanced_level_certificates' => '/high.?school|secondary|diploma|degree|certificate/', 'secondary_school_reports' => '/transcript|report|record/',
        'bachelors_degree' => '/diploma|degree|graduation|certificate/', 'masters_certificate' => '/diploma|degree|graduation|certificate/',
        'degree_transcripts' => '/transcript/', 'masters_transcripts' => '/transcript/',
    ];
    if (!isset($patterns[$misKey])) {
        return '';
    }
    $best = '';
    foreach ($sections as $section) {
        $text = strtolower(preg_replace('/([a-z])([A-Z])/', '$1 $2', $section['key']) . ' ' . $section['label']);
        $text = str_replace('_', ' ', $text);
        if (preg_match($patterns[$misKey], $text)) {
            if ($best === '') {
                $best = $section['key'];
            }
            // Prefer a diploma section over a language, birth or police certificate.
            if (preg_match('/diploma|degree|high.?school/', $text)) {
                return $section['key'];
            }
        }
    }
    if ($best !== '' && str_contains($patterns[$misKey], 'certificate') && preg_match('/english|language|birth|police|criminal|medical|health/i', $best)) {
        return '';
    }
    return $best;
}

/** A copy of the file StudyBridge accepts: unchanged when possible, photos shrunk when above 5 MB. @return array{0:string,1:string,2:bool} path, mime, temporary */
function sb_prepare_file(string $path): array
{
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!isset(SB_MIME[$mime])) {
        throw new InvalidArgumentException('StudyBridge accepts only PDF, JPEG, PNG or WEBP. Convert this file to PDF first.');
    }
    if (filesize($path) <= SB_MAX_FILE) {
        return [$path, $mime, false];
    }
    $size = @getimagesize($path);
    if ($mime === 'application/pdf' || !$size || $size[0] * $size[1] > 50_000_000) {
        throw new InvalidArgumentException('This file is larger than 5 MB. Compress it, then upload the smaller copy.');
    }
    $source = @imagecreatefromstring((string) file_get_contents($path));
    if (!$source) {
        throw new InvalidArgumentException('This picture could not be opened.');
    }
    $scale = min(1, 2400 / max($size[0], $size[1]));
    $width = max(1, (int) ($size[0] * $scale));
    $height = max(1, (int) ($size[1] * $scale));
    $target = imagecreatetruecolor($width, $height);
    imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
    imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
    $turn = function_exists('exif_read_data') && $mime === 'image/jpeg' ? [3 => 180, 6 => -90, 8 => 90][@exif_read_data($path)['Orientation'] ?? 0] ?? 0 : 0;
    if ($turn) {
        $target = imagerotate($target, $turn, 0);
    }
    $temporary = tempnam(sys_get_temp_dir(), 'sb_');
    imagejpeg($target, $temporary, 82);
    clearstatcache(true, $temporary);
    if (filesize($temporary) > SB_MAX_FILE) {
        unlink($temporary);
        throw new InvalidArgumentException('This picture is still larger than 5 MB after compression.');
    }
    return [$temporary, 'image/jpeg', true];
}

/** Upload one file and attach it. The same file is never sent twice to the same section. */
function sb_send_document(mysqli $conn, string $studentId, string $category, string $path, string $name, int $adminId): string
{
    $studentId = sb_id($studentId);
    if (!$conn->execute_query('SELECT 1 FROM study_bridge_students WHERE remote_id = ?', [$studentId])->fetch_row()) {
        throw new InvalidArgumentException('Send the student to StudyBridge first.');
    }
    if (!in_array($category, array_column(sb_doc_sections($conn), 'key'), true)) {
        throw new InvalidArgumentException('Choose a StudyBridge document section.');
    }
    $hash = hash_file('sha256', $path);
    $key = [$studentId, $category, $hash];
    $known = $conn->execute_query(
        'SELECT id, remote_url, file_name, attached FROM study_bridge_documents WHERE student_id = ? AND category = ? AND content_sha256 = ?', $key
    )->fetch_assoc();
    if ($known && $known['attached']) {
        return 'already';
    }
    if (!$known) {
        [$ready, $mime, $temporary] = sb_prepare_file($path);
        $base = trim(preg_replace('/[^A-Za-z0-9._ -]+/', '_', pathinfo($name, PATHINFO_FILENAME)), '. ') ?: 'document';
        try {
            $file = sb_call('POST', '/upload', null, new CURLFile($ready, $mime, substr($base, 0, 100) . '.' . SB_MIME[$mime]), 90);
        } finally {
            if ($temporary) {
                @unlink($ready);
            }
        }
        $known = ['remote_url' => (string) ($file['url'] ?? ''), 'file_name' => sb_str($file['fileName'] ?? $name)];
        if ($known['remote_url'] === '') {
            throw new StudyBridgeError('StudyBridge did not confirm the file upload.');
        }
        $conn->execute_query(
            'INSERT INTO study_bridge_documents (student_id, category, content_sha256, file_name, remote_url, sent_by_admin_id, created_at)
             VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())',
            [...$key, $known['file_name'], $known['remote_url'], $adminId]
        );
    }
    sb_call('POST', '/student-docs/' . rawurlencode($studentId), ['category' => $category, 'url' => $known['remote_url'], 'fileName' => $known['file_name']]);
    $conn->execute_query('UPDATE study_bridge_documents SET attached = 1 WHERE student_id = ? AND category = ? AND content_sha256 = ?', $key);
    return 'sent';
}

/** Every file mentioned anywhere in an answer, with the nearest label. */
function sb_find_files(mixed $node, string $label = ''): array
{
    if (!is_array($node)) {
        return [];
    }
    $files = [];
    $own = sb_str($node['section'] ?? $node['category'] ?? $node['label'] ?? $node['type'] ?? '') ?: $label;
    foreach ($node as $key => $value) {
        if (is_string($value) && (preg_match('/url$/i', (string) $key)) && preg_match('#^(https://|/)#', $value)
            && !preg_match('/image|photo|logo|avatar|banner|online|link/i', (string) $key)) {
            $files[] = [
                'url' => $value, 'id' => sb_str($node['id'] ?? '', 64), 'category' => $own ?: trim(preg_replace('/url$/i', '', (string) $key)),
                'name' => sb_str($node['fileName'] ?? $node['name'] ?? '') ?: ucfirst(trim(preg_replace(['/url$/i', '/([a-z])([A-Z])/'], ['', '$1 $2'], (string) $key))) ?: 'Document',
                'status' => sb_str($node['status'] ?? '', 40),
                'comment' => sb_str($node['comment'] ?? $node['correction'] ?? $node['reviewNote'] ?? '', 500),
            ];
        } elseif (is_array($value)) {
            array_push($files, ...sb_find_files($value, is_string($key) && !in_array($key, ['data', 'docs', 'documents', 'files', 'items', 'sections'], true) ? $key : $own));
        }
    }
    return $files;
}

/* ---------------------------------------------------------------- Payments (real money) */

/** Queue something that costs money. Nothing is charged until an approver confirms it. */
function sb_request_payment(mysqli $conn, string $kind, array $data, int $adminId): int
{
    $student = $conn->execute_query('SELECT remote_id, full_name FROM study_bridge_students WHERE remote_id = ?', [sb_id($data['studentId'])])->fetch_assoc();
    if (!$student) {
        throw new InvalidArgumentException('Send the student to StudyBridge first.');
    }
    $target = sb_id($data['targetId']);
    $lock = 'sb_pay_' . md5($kind . $target . $student['remote_id']);
    if (!$conn->execute_query('SELECT GET_LOCK(?, 3)', [$lock])->fetch_row()[0]) {
        throw new InvalidArgumentException('This request is already being saved.');
    }
    try {
        // Fees can fall due again, so only a paid application or exam blocks a new request for good.
        $blocking = in_array($kind, ['apply', 'csca'], true) ? "'awaiting','processing','unknown','failed','paid'" : "'awaiting','processing','unknown','failed'";
        $open = $conn->execute_query(
            "SELECT status FROM study_bridge_payments WHERE kind = ? AND target_id = ? AND student_id = ? AND status IN ($blocking) LIMIT 1",
            [$kind, $target, $student['remote_id']]
        )->fetch_row();
        if ($open) {
            throw new InvalidArgumentException('This request already exists in Approvals & payments (' . $open[0] . ').');
        }
        $conn->execute_query(
            'INSERT INTO study_bridge_payments (kind, student_id, student_name, target_id, title, amount_note, body, requested_by, created_at)
             VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
            [$kind, $student['remote_id'], $student['full_name'], $target, sb_str($data['title']), sb_str($data['amountNote'] ?? ''), sb_json($data['body'] ?? []), $adminId]
        );
        $id = (int) $conn->insert_id;
        // Random part: the local and live databases must never produce the same payment number.
        $conn->execute_query('UPDATE study_bridge_payments SET request_id = ? WHERE id = ?', ['MIS-' . $id . '-' . bin2hex(random_bytes(6)), $id]);
        return $id;
    } finally {
        $conn->execute_query('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/**
 * Charge one approved request. Callers must have checked that the person may approve.
 * /apply repeats safely with its requestId; the other fees do not, so an unclear answer is checked first.
 */
function sb_pay(mysqli $conn, int $id, int $adminId): array
{
    $conn->execute_query(
        "UPDATE study_bridge_payments SET status = 'unknown', message = 'The last attempt stopped before StudyBridge answered.'
         WHERE id = ? AND status = 'processing' AND decided_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE", [$id]
    );
    $before = $conn->execute_query('SELECT * FROM study_bridge_payments WHERE id = ?', [$id])->fetch_assoc();
    if (!$before) {
        throw new InvalidArgumentException('Payment request not found.');
    }
    $conn->execute_query(
        "UPDATE study_bridge_payments SET status = 'processing', decided_by = ?, decided_at = UTC_TIMESTAMP(), message = ''
         WHERE id = ? AND status = ? AND status IN ('awaiting','failed','unknown')", [$adminId, $id, $before['status']]
    );
    if ($conn->affected_rows !== 1) {
        throw new InvalidArgumentException('This request was already handled. Refresh the page.');
    }
    $finish = static function (string $status, string $message, array $response = [], ?string $applicationId = null) use ($conn, $id): array {
        $conn->execute_query(
            'UPDATE study_bridge_payments SET status = ?, message = ?, response = ?, remote_application_id = COALESCE(?, remote_application_id) WHERE id = ?',
            [$status, mb_substr($message, 0, 500), sb_json($response), $applicationId, $id]
        );
        return ['status' => $status, 'message' => $message];
    };
    $kind = $before['kind'];
    $charged = false;
    try {
        if ($kind === 'apply') {
            $path = '/apply';
            $body = ['requestId' => $before['request_id'], 'studentId' => $before['student_id']] + json_decode($before['body'], true);
        } elseif ($kind === 'csca') {
            $path = '/csca';
            $body = json_decode($before['body'], true);
        } else {
            $fresh = sb_call('GET', '/applications/' . rawurlencode($before['target_id']));
            $fresh = is_array($fresh['application'] ?? null) ? $fresh['application'] : (is_array($fresh['data'] ?? null) ? $fresh['data'] : $fresh);
            $due = sb_due_fees($fresh);
            if ($due !== null && !array_key_exists($kind, $due)) {
                sb_store_application($conn, $fresh + ['id' => $before['target_id']]);
                return $before['status'] === 'unknown'
                    ? $finish('paid', 'StudyBridge no longer lists this fee as due, so the earlier payment went through.')
                    : $finish('failed', 'StudyBridge does not list this fee as due. Nothing was paid.');
            }
            if ($due === null && $before['status'] === 'unknown') {
                return $finish('unknown', 'The MIS cannot tell whether this fee was already paid. Check the wallet movements on StudyBridge before paying again.');
            }
            $path = '/applications/' . rawurlencode($before['target_id']) . '/' . SB_FEES[$kind][1];
            $body = [];
        }
        $charged = true;
        $answer = sb_call('POST', $path, $body, null, 60);
    } catch (StudyBridgeError $error) {
        // No answer or a server fault after the call left: the money may have moved.
        if ($charged && ($error->status === 0 || $error->status >= 500 && $error->status !== 503)) {
            return $finish('unknown', $kind === 'apply'
                ? 'StudyBridge did not confirm. Retry: the same payment number is used, so it cannot be charged twice.'
                : 'StudyBridge did not confirm. Retry: the MIS first checks whether it was already paid.', $error->body);
        }
        if ($kind === 'csca' && ($error->body['code'] ?? '') === 'ALREADY_REGISTERED') {
            return $finish('paid', 'StudyBridge already has this exam registration. Nothing was charged again.', $error->body);
        }
        if (!$charged && $before['status'] === 'unknown') {
            return $finish('unknown', 'Could not check the earlier payment: ' . $error->getMessage());
        }
        return $finish('failed', $error->getMessage() . ' Nothing was paid.', $error->body);
    }

    $applicationId = null;
    $message = 'Paid.';
    if ($kind === 'apply') {
        $applicationId = sb_str($answer['applicationId'] ?? $answer['application']['id'] ?? '', 64) ?: null;
        $missing = array_filter(array_map(static fn (mixed $m): string => sb_str($m), $answer['documents']['missing'] ?? []));
        $message = (!empty($answer['repeated']) ? 'Already submitted earlier, not charged again.' : 'Application submitted and paid.')
            . ($missing ? ' Missing documents: ' . implode(', ', $missing) : '');
    }
    // Record the charge before any follow-up call can fail.
    $result = $finish('paid', $message, $answer, $applicationId);
    try {
        if ($kind === 'apply' && $applicationId !== null) {
            $offerKind = isset(json_decode($before['body'], true)['programId']) ? 'program' : 'scholarship';
            sb_store_application($conn, ['id' => $applicationId, 'studentId' => $before['student_id'], 'status' => 'SUBMITTED', 'createdAt' => gmdate('c'),
                'offer' => ['kind' => $offerKind, 'id' => $before['target_id'], 'programName' => $before['title']], 'studentName' => $before['student_name']]);
        } elseif (isset(SB_FEES[$kind])) {
            $conn->execute_query('UPDATE study_bridge_applications SET alert_fees = NULL WHERE remote_id = ?', [$before['target_id']]);
            $fresh = sb_call('GET', '/applications/' . rawurlencode($before['target_id']));
            sb_store_application($conn, ($fresh['application'] ?? $fresh['data'] ?? $fresh) + ['id' => $before['target_id']]);
        }
        sb_state_set($conn, 'wallet', sb_call('GET', '/wallet/balance'));
    } catch (Throwable $error) {
        error_log('StudyBridge refresh after payment ' . $id . ' failed: ' . $error->getMessage());
    }
    return $result;
}

/* ---------------------------------------------------------------- Alerts */

function sb_alert_signature_ok(string $raw, string $header, string $secret, ?int $now = null): bool
{
    return $secret !== '' && preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/D', $header, $m)
        && abs(($now ?? time()) - (int) $m[1]) <= 300
        && hash_equals(hash_hmac('sha256', $m[1] . '.' . $raw, $secret), $m[2]);
}

/** Save an alert once and apply it. Returns false for an id already handled. */
function sb_handle_alert(mysqli $conn, array $alert): bool
{
    $eventId = sb_str($alert['id'] ?? '', 100);
    $event = sb_str($alert['event'] ?? '', 80);
    if (!preg_match('/^[\x21-\x7e]+$/D', $eventId) || $event === '') {
        throw new InvalidArgumentException('Alert without id or event.');
    }
    $data = is_array($alert['data'] ?? null) ? $alert['data'] : [];
    $applicationId = sb_str($data['applicationId'] ?? '', 64);
    $studentId = sb_str($data['studentId'] ?? '', 64);
    $at = sb_time($alert['createdAt'] ?? null) ?? gmdate('Y-m-d H:i:s.000');
    $conn->begin_transaction();
    try {
        $conn->execute_query(
            'INSERT IGNORE INTO study_bridge_alerts (event_id, event, application_id, student_id, payload, event_at, received_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())',
            [$eventId, $event, $applicationId, $studentId, sb_json($alert), $at]
        );
        if ($conn->affected_rows !== 1) {
            $conn->rollback();
            return false;
        }
        if ($applicationId !== '' && str_starts_with($event, 'application.')) {
            sb_id($applicationId);
            $offer = is_array($data['offer'] ?? null) ? $data['offer'] : [];
            $student = $conn->execute_query('SELECT full_name FROM study_bridge_students WHERE remote_id = ?', [$studentId])->fetch_row();
            $conn->execute_query(
                "INSERT IGNORE INTO study_bridge_applications (remote_id, student_id, status, status_at, offer_kind, offer_id, offer_title, student_name, payload, synced_at)
                 VALUES (?,?,?,NULL,?,?,?,?,'{}',UTC_TIMESTAMP())",
                [$applicationId, $studentId, strtoupper(sb_str($data['status'] ?? 'SUBMITTED', 40)), sb_str($offer['kind'] ?? '', 20), sb_str($offer['id'] ?? '', 64),
                    sb_str($offer['programName'] ?? ''), (string) ($student[0] ?? '')]
            );
            if ($event === 'application.status_changed' && !empty($data['status'])) {
                // Retries can arrive late, so an older alert never overwrites a newer status.
                $conn->execute_query(
                    'UPDATE study_bridge_applications SET status = ?, status_at = ? WHERE remote_id = ? AND (status_at IS NULL OR status_at <= ?)',
                    [strtoupper(sb_str($data['status'], 40)), $at, $applicationId, $at]
                );
            } elseif ($event === 'application.fee_due' && is_array($data['fees'] ?? null)) {
                // Clear the stored copy so the alert's fees show until the next refresh.
                $conn->execute_query(
                    "UPDATE study_bridge_applications SET alert_fees = ?, payload = '{}' WHERE remote_id = ? AND synced_at <= ?",
                    [sb_json($data['fees']), $applicationId, $at]
                );
            } elseif ($event === 'application.documents_issued') {
                $conn->execute_query('UPDATE study_bridge_applications SET documents_ready = 1 WHERE remote_id = ?', [$applicationId]);
            }
        }
        $conn->commit();
        return true;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}
