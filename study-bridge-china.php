<?php
declare(strict_types=1);

/** Study Bridge China: offers, student submission, approvals and tracking through the StudyBridge partner API. */

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/csrf.php';
require_once __DIR__ . '/helpers/study_bridge.php';

$viewer = pcvc_application_report_viewer($conn);
if (!pcvc_admission_report_can_view($viewer)) {
    http_response_code(403);
    exit('Internal admissions access required.');
}
$adminId = (int) $viewer['id'];
$canApprove = pcvc_is_superadmin_role($viewer['role']);
$csrf = pcvc_csrf_token();
$csrfOk = pcvc_csrf_validate_post();
session_write_close();

const SB_MIS_DOCS_EXCLUDED = ['payment_proof']; // internal receipts stay in MIS

/** MIS files of an application: [docKey => [label, paths]] */
function sb_page_mis_documents(array $app): array
{
    $out = [];
    foreach (pcvc_app_documents_for_view($app)['items'] as $item) {
        if ($item['present'] && !in_array($item['key'], SB_MIS_DOCS_EXCLUDED, true)) {
            $out[$item['key']] = $item;
        }
    }
    return $out;
}

function sb_page_application(mysqli $conn, mixed $id): array
{
    $app = $conn->execute_query('SELECT * FROM student_applications WHERE id = ?', [(int) $id])->fetch_assoc();
    if (!$app) {
        throw new InvalidArgumentException('Student application not found.');
    }
    return $app;
}

/** One object from an answer that may wrap it. */
function sb_page_object(array $json, string $name): array
{
    return is_array($json[$name] ?? null) ? $json[$name] : (is_array($json['data'] ?? null) ? $json['data'] : $json);
}

function sb_page_application_row(array $row): array
{
    $fees = [];
    foreach (sb_row_fees($row) as $key => $amount) {
        $fees[] = ['key' => $key, 'label' => SB_FEES[$key][0], 'amount' => $amount];
    }
    return [
        'id' => $row['remote_id'], 'studentId' => $row['student_id'], 'student' => $row['student_name'] ?: ($row['full_name'] ?? ''), 'status' => $row['status'],
        'offer' => $row['offer_title'], 'kind' => $row['offer_kind'], 'appliedAt' => $row['applied_at'], 'statusAt' => $row['status_at'],
        'fees' => $fees, 'documentsReady' => (bool) $row['documents_ready'], 'misId' => isset($row['application_id']) ? (int) $row['application_id'] : null,
    ];
}

const SB_APPLICATION_SELECT = 'SELECT a.*, s.full_name, s.application_id FROM study_bridge_applications a LEFT JOIN study_bridge_students s ON s.remote_id = a.student_id';

function sb_page_get(mysqli $conn, string $action, array $q): array
{
    $text = static fn (string $key, int $max = 100): string => sb_str($q[$key] ?? '', $max);
    $like = static fn (string $value): string => '%' . addcslashes($value, '%_\\') . '%';
    $page = max(1, min(10000, (int) ($q['page'] ?? 1)));
    $size = 30;
    switch ($action) {
        case 'overview':
            $status = array_fill_keys(SB_STATUSES, 0);
            foreach ($conn->query('SELECT status, COUNT(*) n FROM study_bridge_applications GROUP BY status') as $row) {
                $status[$row['status']] = (int) $row['n'];
            }
            $attention = [];
            foreach ($conn->query(SB_APPLICATION_SELECT . " WHERE a.status <> 'REJECTED' ORDER BY a.status_at DESC LIMIT 1000") as $row) {
                $row = sb_page_application_row($row);
                if ($row['fees'] || $row['documentsReady']) {
                    $attention[] = $row;
                }
            }
            $one = static fn (string $sql): int => (int) $conn->query($sql)->fetch_row()[0];
            $catalog = [];
            foreach (array_keys(SB_CATALOG) as $kind) {
                $catalog[$kind] = ['at' => (sb_state($conn, 'catalog_' . $kind) ?? [])['at'] ?? null,
                    'count' => (int) $conn->execute_query('SELECT COUNT(*) FROM study_bridge_offers WHERE kind = ? AND is_open = 1', [$kind])->fetch_row()[0]];
            }
            return [
                'status' => $status, 'attention' => array_slice($attention, 0, 12), 'attentionTotal' => count($attention), 'wallet' => sb_wallet($conn),
                'students' => $one('SELECT COUNT(*) FROM study_bridge_students'),
                'awaiting' => $one("SELECT COUNT(*) FROM study_bridge_payments WHERE status IN ('awaiting','unknown')"),
                'alerts' => $one('SELECT COUNT(*) FROM study_bridge_alerts WHERE read_at IS NULL'),
                'sentStudents' => $one('SELECT COUNT(*) FROM study_bridge_students WHERE sent_by_admin_id IS NOT NULL AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY'),
                'sentFiles' => $one('SELECT COUNT(*) FROM study_bridge_documents WHERE created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY'),
                'queued' => $one("SELECT COUNT(*) FROM study_bridge_student_queue WHERE status = 'pending'"),
                'catalog' => $catalog, 'tracking' => sb_state($conn, 'tracking'), 'alertsReady' => sb_env('STUDYBRIDGE_ALERT_SECRET') !== '',
            ];

        case 'offers':
            $kind = isset(SB_CATALOG[$text('kind')]) ? $text('kind') : 'scholarship';
            $where = ['kind = ?'];
            $params = [$kind];
            if ($kind !== 'university') {
                $where[] = 'is_open = 1';
            }
            foreach (preg_split('/\s+/', $text('q'), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $where[] = "CONCAT_WS(' ', title, code, university, city, province, field) LIKE ?";
                $params[] = $like($word);
            }
            foreach (['degree', 'language', 'field', 'intake', 'coverage_type', 'city'] as $column) {
                if ($text($column) !== '') {
                    $where[] = "$column = ?";
                    $params[] = $text($column);
                }
            }
            if (!empty($q['free'])) {
                $where[] = 'tuition_after = 0';
            }
            $sql = ' FROM study_bridge_offers WHERE ' . implode(' AND ', $where);
            $total = (int) $conn->execute_query('SELECT COUNT(*)' . $sql, $params)->fetch_row()[0];
            $rows = $conn->execute_query(
                'SELECT remote_id id, code, title, university, city, province, degree, language, field, intake, coverage_type coverage, deadline,
                    tuition_original original, tuition_after tuition, currency, is_hot hot' . $sql
                . ' ORDER BY is_hot DESC, (deadline IS NULL OR deadline < UTC_DATE()), deadline, title LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size), $params
            )->fetch_all(MYSQLI_ASSOC);
            $filters = [];
            if ($page === 1) {
                foreach (['degree', 'language', 'field', 'intake', 'coverage_type', 'city'] as $column) {
                    $filters[$column] = array_column($conn->execute_query(
                        "SELECT DISTINCT $column FROM study_bridge_offers WHERE kind = ? AND is_open = 1 AND $column <> '' ORDER BY $column LIMIT 300", [$kind]
                    )->fetch_all(), 0);
                }
            }
            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $size)), 'filters' => $filters];

        case 'offer':
            $kind = $text('kind');
            if (!isset(SB_CATALOG[$kind])) {
                throw new InvalidArgumentException('Unknown offer.');
            }
            $id = sb_id($q['id'] ?? '');
            $row = $conn->execute_query('SELECT payload FROM study_bridge_offers WHERE kind = ? AND remote_id = ?', [$kind, $id])->fetch_row();
            $offer = $row ? json_decode($row[0], true) : [];
            $note = '';
            try {
                $live = sb_call('GET', '/' . SB_CATALOG[$kind] . '/' . $id . ($text('lang') === 'fr' ? '?lang=fr' : ''));
                $offer = sb_page_object($live, $kind);
            } catch (StudyBridgeError $error) {
                if (!$offer) {
                    throw $error;
                }
                $note = 'Showing the saved copy. ' . $error->getMessage();
            }
            return ['offer' => $offer, 'agency' => sb_agency_prices($offer), 'note' => $note];

        case 'mis_search':
            $words = preg_split('/\s+/', $text('q'), -1, PREG_SPLIT_NO_EMPTY);
            if (mb_strlen($text('q')) < 2) {
                throw new InvalidArgumentException('Type at least two characters.');
            }
            $where = [];
            $params = [];
            foreach ($words as $word) {
                $where[] = "CONCAT_WS(' ', a.first_name, a.middle_name, a.last_name, a.email, a.phone_number, a.passport_number, a.application_id) LIKE ?";
                $params[] = $like($word);
            }
            return ['rows' => $conn->execute_query(
                "SELECT a.id, TRIM(CONCAT_WS(' ', a.first_name, a.middle_name, a.last_name)) name, a.email, a.application_id reference, a.dob,
                    s.remote_id remoteId, q.status queued, q.message queuedMessage
                 FROM student_applications a LEFT JOIN study_bridge_students s ON s.application_id = a.id
                 LEFT JOIN study_bridge_student_queue q ON q.application_id = a.id AND q.status = 'pending'
                 WHERE " . implode(' AND ', $where) . ' ORDER BY a.id DESC LIMIT 25', $params
            )->fetch_all(MYSQLI_ASSOC)];

        case 'students':
            $params = [$like($text('q'))];
            $from = " FROM study_bridge_students s WHERE CONCAT_WS(' ', s.full_name, s.email, s.passport_no, s.nationality) LIKE ?";
            $total = (int) $conn->execute_query('SELECT COUNT(*)' . $from, $params)->fetch_row()[0];
            return ['total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $size)), 'rows' => $conn->execute_query(
                'SELECT s.remote_id id, s.application_id misId, s.full_name name, s.nationality, s.email, s.created_at createdAt,
                    (SELECT COUNT(*) FROM study_bridge_documents d WHERE d.student_id = s.remote_id AND d.attached = 1) files,
                    (SELECT COUNT(*) FROM study_bridge_applications a WHERE a.student_id = s.remote_id) applications'
                . $from . ' ORDER BY s.created_at DESC, s.full_name LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size), $params
            )->fetch_all(MYSQLI_ASSOC)];

        case 'student': // by MIS id, or by StudyBridge id for students not linked to MIS
            $link = !empty($q['remoteId'])
                ? $conn->execute_query('SELECT * FROM study_bridge_students WHERE remote_id = ?', [sb_id($q['remoteId'])])->fetch_assoc()
                : $conn->execute_query('SELECT * FROM study_bridge_students WHERE application_id = ?', [(int) ($q['misId'] ?? 0)])->fetch_assoc();
            $misId = (int) ($link['application_id'] ?? $q['misId'] ?? 0);
            $app = $misId > 0 ? sb_page_application($conn, $misId) : null;
            if (!$app && !$link) {
                throw new InvalidArgumentException('Student not found.');
            }
            $notes = [];
            $sections = [];
            $remote = [];
            try {
                $sections = sb_doc_sections($conn);
                if ($link) {
                    $remote = sb_find_files(sb_call('GET', '/student-docs/' . $link['remote_id']));
                }
            } catch (StudyBridgeError $error) {
                $notes[] = 'StudyBridge documents could not be loaded. ' . $error->getMessage();
            }
            $docs = [];
            foreach ($app ? sb_page_mis_documents($app) : [] as $key => $item) {
                foreach ($item['paths'] as $index => $path) {
                    $docs[] = ['key' => $key, 'index' => $index, 'label' => $item['label'], 'name' => basename($path), 'url' => $item['urls'][$index],
                        'section' => sb_guess_section($key, $sections)];
                }
            }
            $draft = $app ? sb_student_draft($conn, $app) : [];
            if ($link) {
                $saved = json_decode($link['payload'], true) ?: [];
                foreach (['fullName', 'nationality', 'dateOfBirth', 'gender', 'email', 'phone', 'passportNo', 'notes'] as $field) {
                    if (sb_str($saved[$field] ?? '') !== '') {
                        $draft[$field] = $field === 'dateOfBirth' ? (sb_date($saved[$field]) ?? '') : sb_str($saved[$field], 2000);
                    }
                }
            }
            $queued = $misId > 0
                ? $conn->execute_query("SELECT message FROM study_bridge_student_queue WHERE application_id = ? AND status = 'pending'", [$misId])->fetch_assoc()
                : null;
            return [
                'misId' => $misId ?: null, 'remoteId' => $link['remote_id'] ?? null, 'queued' => $queued ?: null,
                'draft' => $draft, 'docs' => $docs, 'sections' => $sections, 'remoteDocs' => $remote, 'notes' => $notes,
                'sent' => $link ? $conn->execute_query('SELECT category, file_name name, created_at at FROM study_bridge_documents WHERE student_id = ? AND attached = 1 ORDER BY id DESC', [$link['remote_id']])->fetch_all(MYSQLI_ASSOC) : [],
                'applications' => $link ? array_map(sb_page_application_row(...), $conn->execute_query(SB_APPLICATION_SELECT . ' WHERE a.student_id = ? ORDER BY a.applied_at DESC', [$link['remote_id']])->fetch_all(MYSQLI_ASSOC)) : [],
            ];

        case 'applications':
            $where = ["CONCAT_WS(' ', a.student_name, s.full_name, a.offer_title) LIKE ?"];
            $params = [$like($text('q'))];
            if ($text('status') !== '') {
                $where[] = 'a.status = ?';
                $params[] = $text('status');
            }
            $tail = ' WHERE ' . implode(' AND ', $where);
            $total = (int) $conn->execute_query('SELECT COUNT(*) FROM study_bridge_applications a LEFT JOIN study_bridge_students s ON s.remote_id = a.student_id' . $tail, $params)->fetch_row()[0];
            return ['total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $size)),
                'rows' => array_map(sb_page_application_row(...), $conn->execute_query(SB_APPLICATION_SELECT . $tail . ' ORDER BY COALESCE(a.applied_at, a.status_at) DESC LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size), $params)->fetch_all(MYSQLI_ASSOC))];

        case 'application':
            $id = sb_id($q['id'] ?? '');
            $note = '';
            $extra = [];
            try {
                $live = sb_page_object(sb_call('GET', '/applications/' . $id), 'application');
                sb_store_application($conn, $live + ['id' => $id]);
                foreach (['serviceFee' => '/applications/' . $id . '/service-fee-info', 'forms' => '/application-forms/application/' . $id] as $name => $path) {
                    try {
                        $extra[$name] = sb_call('GET', $path);
                    } catch (StudyBridgeError) {
                        // optional details
                    }
                }
            } catch (StudyBridgeError $error) {
                $note = 'Showing the saved copy. ' . $error->getMessage();
            }
            $row = $conn->execute_query(SB_APPLICATION_SELECT . ' WHERE a.remote_id = ?', [$id])->fetch_assoc();
            if (!$row) {
                throw new InvalidArgumentException('Application not found.');
            }
            $payload = json_decode($row['payload'], true) ?: [];
            return ['application' => sb_page_application_row($row), 'files' => sb_find_files($payload), 'note' => $note, 'serviceFee' => $extra['serviceFee'] ?? null,
                'remarks' => sb_str($payload['note'] ?? $payload['adminNote'] ?? $payload['rejectionReason'] ?? '', 1000), 'forms' => sb_find_files($extra['forms'] ?? []),
                'history' => $conn->execute_query('SELECT event, payload, event_at at FROM study_bridge_alerts WHERE application_id = ? ORDER BY event_at DESC LIMIT 50', [$id])->fetch_all(MYSQLI_ASSOC)];

        case 'payments':
            $rows = $conn->query(
                "SELECT p.id, p.kind, p.status, p.student_name student, p.title, p.amount_note amount, p.message, p.created_at createdAt, p.decided_at decidedAt, p.request_id requestId,
                    COALESCE(NULLIF(r.full_name, ''), r.username) requestedBy, COALESCE(NULLIF(d.full_name, ''), d.username) decidedBy
                 FROM study_bridge_payments p LEFT JOIN admins r ON r.id = p.requested_by LEFT JOIN admins d ON d.id = p.decided_by
                 ORDER BY FIELD(p.status, 'awaiting', 'unknown', 'processing', 'failed', 'paid', 'cancelled'), p.id DESC LIMIT 300"
            )->fetch_all(MYSQLI_ASSOC);
            foreach ($rows as &$row) {
                $row['label'] = match ($row['kind']) {
                    'apply' => 'Application', 'csca' => 'CSCA exam', default => SB_FEES[$row['kind']][0] ?? $row['kind'],
                };
            }
            unset($row);
            return ['rows' => $rows, 'wallet' => sb_wallet($conn)];

        case 'movements':
            return ['rows' => array_slice(sb_rows(sb_call('GET', '/wallet/transactions'), 'transactions'), 0, 100)];

        case 'alerts':
            return ['rows' => array_map(static function (array $row): array {
                $row['data'] = json_decode($row['payload'], true)['data'] ?? [];
                unset($row['payload']);
                return $row;
            }, $conn->query('SELECT l.event_id id, l.event, l.application_id applicationId, l.payload, l.event_at at, l.read_at readAt, s.full_name student
                FROM study_bridge_alerts l LEFT JOIN study_bridge_students s ON s.remote_id = l.student_id ORDER BY l.received_at DESC LIMIT 200')->fetch_all(MYSQLI_ASSOC))];

        case 'csca':
            $mine = sb_call('GET', '/csca/mine');
            return ['sessions' => is_array($mine['sessions'] ?? null) ? $mine['sessions'] : [], 'service' => is_array($mine['service'] ?? null) ? $mine['service'] : [],
                'registrations' => sb_rows(array_diff_key($mine, ['sessions' => 1, 'service' => 1]), 'registrations', 'mine')];

        case 'news':
            $cached = sb_state($conn, 'news');
            if (!is_array($cached) || ($cached['at'] ?? 0) < time() - 3600) {
                $cached = ['at' => time(), 'news' => array_slice(sb_rows(sb_call('GET', '/news?limit=12'), 'news'), 0, 12),
                    'events' => array_slice(sb_rows(sb_call('GET', '/events?when=upcoming'), 'events'), 0, 12)];
                sb_state_set($conn, 'news', $cached);
            }
            return $cached;
    }
    throw new InvalidArgumentException('Unknown action.');
}

function sb_page_post(mysqli $conn, string $action, array $p, int $adminId, bool $canApprove): array
{
    $approver = static function () use ($canApprove): void {
        if (!$canApprove) {
            throw new InvalidArgumentException('Only a superadmin, director or secretary can approve payments.');
        }
    };
    switch ($action) {
        case 'sync_catalog':
            return sb_sync_catalog_page($conn, (string) ($p['kind'] ?? ''), (int) ($p['page'] ?? 1), (string) ($p['run'] ?? ''));

        case 'sync_tracking':
            $errors = sb_sync_tracking($conn);
            $queue = sb_flush_student_queue($conn);
            return ['errors' => (object) $errors, 'queue' => $queue];

        case 'send_student':
            $applicationId = (int) sb_page_application($conn, $p['misId'] ?? 0)['id'];
            try {
                $result = sb_send_student($conn, $applicationId, $p, $adminId);
                sb_queue_clear($conn, $applicationId, (string) $result['id']);
                return $result;
            } catch (StudyBridgeError $error) {
                if (in_array($error->status, [0, 401, 403, 429, 503], true)) {
                    sb_queue_save($conn, $applicationId, $p, $adminId, $error->getMessage());
                    return ['id' => null, 'created' => false, 'queued' => true, 'message' => $error->getMessage()];
                }
                throw $error;
            }

        case 'send_document':
            $studentId = sb_id($p['studentId'] ?? '');
            $section = (string) ($p['section'] ?? '');
            if (isset($_FILES['file'])) {
                $file = $_FILES['file'];
                if (!is_string($file['tmp_name'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                    throw new InvalidArgumentException('The upload failed. Choose the file again.');
                }
                return ['result' => sb_send_document($conn, $studentId, $section, $file['tmp_name'], (string) $file['name'], $adminId)];
            }
            $link = $conn->execute_query('SELECT application_id FROM study_bridge_students WHERE remote_id = ?', [$studentId])->fetch_row();
            $docs = sb_page_mis_documents(sb_page_application($conn, $link[0] ?? 0));
            $path = $docs[(string) ($p['docKey'] ?? '')]['paths'][(int) ($p['docIndex'] ?? -1)] ?? null;
            $full = $path !== null ? pcvc_secure_file_resolve($path) : null;
            if ($full === null) {
                throw new InvalidArgumentException('This file is missing from the MIS storage.');
            }
            return ['result' => sb_send_document($conn, $studentId, $section, $full, basename($path), $adminId)];

        case 'remove_document':
            sb_call('DELETE', '/student-docs/' . sb_id($p['studentId'] ?? '') . '/' . sb_id($p['docId'] ?? ''));
            // Let the same file be attached again later.
            $conn->execute_query('UPDATE study_bridge_documents SET attached = 0 WHERE student_id = ? AND remote_url = ?', [(string) $p['studentId'], (string) ($p['url'] ?? '')]);
            return [];

        case 'request_apply':
            $kind = ($p['kind'] ?? '') === 'program' ? 'program' : 'scholarship';
            $offer = $conn->execute_query('SELECT remote_id, title, code, is_open, payload FROM study_bridge_offers WHERE kind = ? AND remote_id = ?', [$kind, sb_id($p['offerId'] ?? '')])->fetch_assoc();
            if (!$offer || !$offer['is_open']) {
                throw new InvalidArgumentException('This offer is closed or no longer listed.');
            }
            $fee = sb_agency_prices(json_decode($offer['payload'], true))['applicationFee'] ?? '';
            return ['id' => sb_request_payment($conn, 'apply', ['studentId' => $p['studentId'] ?? '', 'targetId' => $offer['remote_id'],
                'title' => $offer['title'] . ($offer['code'] !== '' ? ' (' . $offer['code'] . ')' : ''),
                'amountNote' => $fee !== '' ? 'Application fee ' . $fee . ', plus any university fee due now' : 'StudyBridge did not give the fee', 'body' => [$kind . 'Id' => $offer['remote_id']]], $adminId)];

        case 'request_fee':
            $row = $conn->execute_query('SELECT * FROM study_bridge_applications WHERE remote_id = ?', [sb_id($p['applicationId'] ?? '')])->fetch_assoc();
            $fee = (string) ($p['fee'] ?? '');
            $fees = $row ? sb_row_fees($row) : [];
            if (!$row || !isset(SB_FEES[$fee]) || !array_key_exists($fee, $fees)) {
                throw new InvalidArgumentException('StudyBridge does not list this fee as due.');
            }
            return ['id' => sb_request_payment($conn, $fee, ['studentId' => $row['student_id'], 'targetId' => $row['remote_id'], 'title' => $row['offer_title'],
                'amountNote' => $fees[$fee] !== null ? number_format((float) $fees[$fee], 2) . ' CNY' : 'Amount shown on StudyBridge'], $adminId)];

        case 'request_csca':
            $subjects = [];
            foreach (is_array($p['subjects'] ?? null) ? $p['subjects'] : [] as $entry) {
                [$subject, $language] = array_pad(explode('|', (string) $entry, 2), 2, '');
                $chineseOnly = str_starts_with($subject, 'CHINESE_');
                if (!in_array($subject, ['CHINESE_HUMANITIES', 'CHINESE_STEM', 'MATH', 'PHYSICS', 'CHEMISTRY'], true) || !in_array($language, $chineseOnly ? ['Chinese'] : ['English', 'Chinese'], true)) {
                    throw new InvalidArgumentException('Choose valid exam subjects.');
                }
                $subjects[$subject] = ['subject' => $subject, 'language' => $language];
            }
            $email = trim((string) ($p['email'] ?? ''));
            if (!$subjects || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Choose at least one subject and enter the student\'s own email.');
            }
            $service = sb_call('GET', '/csca/service');
            $price = $service[count($subjects) === 1 ? 'priceOne' : 'priceTwoOrMore'] ?? null;
            return ['id' => sb_request_payment($conn, 'csca', ['studentId' => $p['studentId'] ?? '', 'targetId' => $p['sessionId'] ?? '', 'title' => 'CSCA: ' . implode(', ', array_keys($subjects)),
                'amountNote' => is_numeric($price) ? $price . ' CNY' : 'Price shown on StudyBridge',
                'body' => ['studentId' => sb_id($p['studentId'] ?? ''), 'sessionId' => sb_id($p['sessionId'] ?? ''), 'candidateEmail' => $email, 'subjects' => array_values($subjects)]], $adminId)];

        case 'cancel_csca':
            $approver();
            sb_call('POST', '/csca/' . sb_id($p['id'] ?? '') . '/cancel', []);
            return [];

        case 'pay':
            $approver();
            return sb_pay($conn, (int) ($p['id'] ?? 0), $adminId);

        case 'cancel':
            // The person who asked, or an approver, may withdraw a request that was not charged.
            $conn->execute_query(
                "UPDATE study_bridge_payments SET status = 'cancelled', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status IN ('awaiting','failed')" . ($canApprove ? '' : ' AND requested_by = ' . $adminId),
                [$adminId, (int) ($p['id'] ?? 0)]
            );
            if ($conn->affected_rows !== 1) {
                throw new InvalidArgumentException('This request can no longer be cancelled.');
            }
            return [];

        case 'alerts_read':
            $conn->query('UPDATE study_bridge_alerts SET read_at = UTC_TIMESTAMP() WHERE read_at IS NULL');
            return [];

        case 'match':
            $body = ['country' => sb_str($p['country'] ?? '', 100), 'level' => sb_str($p['level'] ?? '', 20)];
            if ($body['country'] === '' || !in_array($body['level'], ['Bachelor', 'Master', 'Doctoral', 'Language'], true)) {
                throw new InvalidArgumentException('Enter the country and level.');
            }
            foreach (['field', 'gradeSystem', 'grade', 'language'] as $key) {
                if (sb_str($p[$key] ?? '') !== '') {
                    $body[$key] = sb_str($p[$key], 100);
                }
            }
            if ((int) ($p['age'] ?? 0) > 0) {
                $body['age'] = (int) $p['age'];
            }
            if (!empty($p['fullOnly'])) {
                $body['fullOnly'] = true;
            }
            return ['rows' => array_map(static fn (array $row): array => is_array($row['scholarship'] ?? null) ? $row['scholarship'] + ['score' => $row['score'] ?? null] : $row,
                sb_rows(sb_call('POST', '/matcher/match', $body), 'matches', 'scholarships'))];
    }
    throw new InvalidArgumentException('Unknown action.');
}

if (isset($_GET['file'])) {
    try {
        [$status, $body] = sb_http('GET', '/uploads/proxy?url=' . rawurlencode(sb_str($_GET['file'], 2000)), timeout: 60);
    } catch (StudyBridgeError) {
        $status = 0;
        $body = '';
    }
    $mime = $status === 200 ? (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($body) : '';
    if (!isset(SB_MIME[$mime])) {
        http_response_code(404);
        exit('StudyBridge could not provide this file.');
    }
    $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', pathinfo(sb_str($_GET['name'] ?? ''), PATHINFO_FILENAME)) ?: 'studybridge-document';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($body));
    header('Content-Disposition: attachment; filename="' . $name . '.' . SB_MIME[$mime] . '"');
    exit($body);
}

if (isset($_GET['api'])) {
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    try {
        if ($post && !$csrfOk) {
            throw new InvalidArgumentException('Your session changed. Reload the page and try again.');
        }
        $data = $post ? sb_page_post($conn, (string) $_GET['api'], $_POST, $adminId, $canApprove) : sb_page_get($conn, (string) $_GET['api'], $_GET);
        $answer = ['ok' => true, 'data' => $data];
    } catch (InvalidArgumentException | StudyBridgeError $error) {
        http_response_code($error instanceof StudyBridgeError ? 502 : 400);
        $answer = ['ok' => false, 'error' => $error->getMessage()];
    } catch (Throwable $error) {
        error_log('Study Bridge China: ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
        http_response_code(500);
        $answer = ['ok' => false, 'error' => 'The MIS could not complete this. Try again.'];
    }
    header('Content-Type: application/json; charset=utf-8');
    exit(sb_json($answer));
}

$asset = static fn (string $name): string => 'assets/study-bridge/' . $name . '?v=' . filemtime(__DIR__ . '/assets/study-bridge/' . $name);
$tabs = ['overview' => 'Overview', 'offers' => 'Offers', 'students' => 'Students', 'applications' => 'Applications', 'payments' => 'Approvals & payments',
    'alerts' => 'Alerts', 'csca' => 'CSCA exam', 'news' => 'News & events'];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Study Bridge China</title>
    <link rel="stylesheet" href="<?= $asset('app.css') ?>">
</head>
<body data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>" data-approve="<?= (int) $canApprove ?>">
<main>
    <header class="top">
        <div>
            <h1>Study Bridge China</h1>
            <p id="freshness" class="muted">Loading…</p>
        </div>
        <button class="btn" id="refresh">Refresh from StudyBridge</button>
    </header>
    <div id="banner" class="banner" role="alert" hidden></div>
    <nav class="tabs" role="tablist" aria-label="Study Bridge China">
        <?php foreach ($tabs as $key => $label): ?>
            <button role="tab" id="tab-<?= $key ?>" data-tab="<?= $key ?>" aria-controls="view" aria-selected="false"><?= htmlspecialchars($label) ?><span class="count" hidden></span></button>
        <?php endforeach; ?>
    </nav>
    <section id="view" role="tabpanel" aria-live="polite"></section>
</main>
<dialog id="dialog"><div class="dialog-head"><h2 id="dialog-title"></h2><button class="btn plain" id="dialog-close" aria-label="Close">✕</button></div><div id="dialog-body"></div></dialog>
<div id="toast" role="status" hidden></div>
<script src="<?= $asset('app.js') ?>"></script>
</body>
</html>
