<?php
session_start();
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/datetime_utc.php';
require_once "../helpers/response.php";
require_once __DIR__ . '/../helpers/role.php';
require_once __DIR__ . '/../includes/company_branding.php';
require_once __DIR__ . '/../helpers/application_filters.php';
require_once __DIR__ . '/../helpers/study_choice_admin_actions.php';
require_once __DIR__ . '/../helpers/related_program_suggestions.php';
require_once __DIR__ . '/../helpers/application_documents_admin.php';
require_once __DIR__ . '/../helpers/global_document_attach.php';
require_once __DIR__ . '/../helpers/self_registration.php';
require_once __DIR__ . '/../helpers/company_view_as.php';
require_once __DIR__ . '/../helpers/caq_status.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

function pcvc_require_visible_application(mysqli $conn, int $applicationId): void
{
    if ($applicationId < 1) {
        jsonResponse('Application not found', false, 404);
    }
    $viewer = pcvc_application_report_viewer($conn);
    if ($viewer['id'] < 1) {
        jsonResponse('Please sign in.', false, 401);
    }
    if ($viewer['scope'] === 'own' && !pcvc_viewer_can_see_application($conn, $applicationId, $viewer)) {
        jsonResponse('Application not found', false, 404);
    }
}

/**
 * Maps used to roll applications into inline / independent company folds.
 *
 * @return array{
 *   companies:array<int,array{id:int,name:string,email:string,kind:string}>,
 *   member_to_company:array<int,int>,
 *   email_to_company:array<string,int>,
 *   share_to_company:array<int,int>
 * }
 */
function pcvc_application_company_charge_maps(mysqli $conn): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $maps = [
        'companies' => [],
        'member_to_company' => [],
        'email_to_company' => [],
        'share_to_company' => [],
    ];

    if (!function_exists('pcvc_company_member_admin_ids') && is_file(__DIR__ . '/../helpers/company_view_as.php')) {
        require_once __DIR__ . '/../helpers/company_view_as.php';
    }
    if (!function_exists('pcvc_company_mis_ensure_schema') && is_file(__DIR__ . '/../helpers/company_mis_instances.php')) {
        require_once __DIR__ . '/../helpers/company_mis_instances.php';
    }

    $misByAdmin = [];
    if (function_exists('pcvc_company_mis_ensure_schema')) {
        pcvc_company_mis_ensure_schema($conn);
        $misRes = @$conn->query(
            "SELECT linked_admin_id, company_name, slug, public_url
             FROM company_mis_instances
             WHERE status = 'active' AND linked_admin_id IS NOT NULL AND linked_admin_id > 0"
        );
        if ($misRes) {
            while ($row = $misRes->fetch_assoc()) {
                $aid = (int) ($row['linked_admin_id'] ?? 0);
                if ($aid > 0) {
                    $misByAdmin[$aid] = $row;
                }
            }
            $misRes->free();
        }
    }

    $coRes = @$conn->query(
        "SELECT id, email, company_name, account_type, role
         FROM admins
         WHERE id > 0
           AND (
             LOWER(TRIM(COALESCE(account_type,''))) = 'company'
             OR (company_name IS NOT NULL AND TRIM(company_name) <> '' AND LOWER(TRIM(COALESCE(role,''))) = 'agent')
           )"
    );
    if ($coRes) {
        while ($row = $coRes->fetch_assoc()) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $name = trim((string) ($row['company_name'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($row['email'] ?? '')) !== ''
                    ? trim((string) $row['email'])
                    : ('Company #' . $id);
            }
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $kind = isset($misByAdmin[$id]) ? 'mis_company' : 'company';
            if (isset($misByAdmin[$id])) {
                $misName = trim((string) ($misByAdmin[$id]['company_name'] ?? ''));
                if ($misName !== '') {
                    $name = $misName;
                }
            }
            $maps['companies'][$id] = [
                'id' => $id,
                'name' => $name,
                'email' => $email,
                'kind' => $kind,
            ];
            $maps['member_to_company'][$id] = $id;
            if ($email !== '') {
                $maps['email_to_company'][$email] = $id;
            }
            if (function_exists('pcvc_company_member_admin_ids')) {
                foreach (pcvc_company_member_admin_ids($conn, $id) as $memberId) {
                    $memberId = (int) $memberId;
                    if ($memberId > 0) {
                        $maps['member_to_company'][$memberId] = $id;
                    }
                }
            }
        }
        $coRes->free();
    }

    if (function_exists('pcvc_company_app_shares_ensure_schema')) {
        pcvc_company_app_shares_ensure_schema($conn);
        $shareRes = @$conn->query(
            'SELECT application_id, company_admin_id FROM application_company_shares'
        );
        if ($shareRes) {
            while ($row = $shareRes->fetch_assoc()) {
                $appId = (int) ($row['application_id'] ?? 0);
                $coId = (int) ($row['company_admin_id'] ?? 0);
                if ($appId > 0 && $coId > 0 && isset($maps['companies'][$coId])) {
                    $maps['share_to_company'][$appId] = $coId;
                }
            }
            $shareRes->free();
        }
    }

    $cache = $maps;

    return $cache;
}

function pcvc_application_charge_from_row(array $r, ?array $companyMaps = null): array
{
    $assignedId = (int) ($r['assigned_to_admin_id'] ?? 0);
    $assigneeType = strtolower(trim((string) ($r['assignee_account_type'] ?? '')));
    $assigneeCompany = trim((string) ($r['assignee_company_name'] ?? ''));
    $assigneeName = trim((string) ($r['assigned_person_name'] ?? ''));
    $assigneeEmail = strtolower(trim((string) ($r['assignee_email'] ?? '')));
    $assigneeRole = (string) ($r['assignee_role'] ?? '');
    $agentEmail = strtolower(trim((string) ($r['agent_email'] ?? '')));
    $agentName = trim(trim((string) ($r['agent_first_name'] ?? '')) . ' ' . trim((string) ($r['agent_last_name'] ?? '')));
    $agentType = strtolower(trim((string) ($r['agent_account_type'] ?? '')));
    $agentCompany = trim((string) ($r['agent_company_name'] ?? ''));
    $agentRole = (string) ($r['agent_admin_role'] ?? '');
    $appId = (int) ($r['id'] ?? 0);

    $companyCharge = static function (int $companyId, array $maps): ?array {
        if ($companyId < 1 || !isset($maps['companies'][$companyId])) {
            return null;
        }
        $co = $maps['companies'][$companyId];
        $kind = (string) ($co['kind'] ?? 'company');
        $prefix = $kind === 'mis_company' ? 'mis' : 'company';

        return [
            'key' => $prefix . ':' . $companyId,
            'name' => (string) ($co['name'] ?? ('Company #' . $companyId)),
            'email' => (string) ($co['email'] ?? ''),
            'kind' => $kind,
        ];
    };

    if (is_array($companyMaps)) {
        if ($assignedId > 0 && isset($companyMaps['member_to_company'][$assignedId])) {
            $hit = $companyCharge((int) $companyMaps['member_to_company'][$assignedId], $companyMaps);
            if ($hit !== null) {
                return $hit;
            }
        }
        if ($agentEmail !== '' && isset($companyMaps['email_to_company'][$agentEmail])) {
            $hit = $companyCharge((int) $companyMaps['email_to_company'][$agentEmail], $companyMaps);
            if ($hit !== null) {
                return $hit;
            }
        }
        if ($appId > 0 && isset($companyMaps['share_to_company'][$appId])) {
            $hit = $companyCharge((int) $companyMaps['share_to_company'][$appId], $companyMaps);
            if ($hit !== null) {
                return $hit;
            }
        }
    }

    if ($assignedId > 0) {
        $kind = pcvc_charge_kind($assigneeType, $assigneeRole, $assigneeCompany);
        if (in_array($kind, ['company', 'mis_company'], true)) {
            $name = $assigneeCompany !== ''
                ? $assigneeCompany
                : ($assigneeName !== '' ? $assigneeName : ($assigneeEmail !== '' ? $assigneeEmail : ('Company #' . $assignedId)));
            $prefix = $kind === 'mis_company' ? 'mis' : 'company';

            return [
                'key' => $prefix . ':' . $assignedId,
                'name' => $name,
                'email' => $assigneeEmail,
                'kind' => $kind,
            ];
        }
        $name = $assigneeName !== '' ? $assigneeName : ($assigneeEmail !== '' ? $assigneeEmail : ('Staff #' . $assignedId));

        return [
            'key' => ($kind === 'agent' ? 'agent-id:' : 'staff:') . $assignedId,
            'name' => $name,
            'email' => $assigneeEmail,
            'kind' => $kind,
        ];
    }

    if ($agentEmail !== '' || $agentName !== '') {
        $kind = pcvc_charge_kind($agentType, $agentRole, $agentCompany, true);
        if (in_array($kind, ['company', 'mis_company'], true)) {
            $name = $agentCompany !== '' ? $agentCompany : ($agentName !== '' ? $agentName : $agentEmail);
            $prefix = $kind === 'mis_company' ? 'mis' : 'company';

            return [
                'key' => $agentEmail !== '' ? ($prefix . '-email:' . $agentEmail) : ($prefix . '-name:' . strtolower($name)),
                'name' => $name,
                'email' => $agentEmail,
                'kind' => $kind,
            ];
        }
        $name = $agentName !== '' ? $agentName : $agentEmail;

        return [
            'key' => $agentEmail !== '' ? ('agent:' . $agentEmail) : ('agent-name:' . strtolower($name)),
            'name' => $name,
            'email' => $agentEmail,
            'kind' => $kind === 'staff' ? 'agent' : $kind,
        ];
    }

    return [
        'key' => 'unassigned',
        'name' => 'Unassigned',
        'email' => '',
        'kind' => 'unassigned',
    ];
}

function pcvc_charge_kind(string $accountType, string $role, string $companyName, bool $fromAgentFields = false): string
{
    if ($accountType === 'company') {
        return 'company';
    }
    if ($companyName !== '' && ($accountType === 'company' || pcvc_is_agent_role($role))) {
        return 'company';
    }
    if (pcvc_is_agent_role($role)) {
        return 'agent';
    }
    if ($fromAgentFields) {
        return 'agent';
    }

    return 'staff';
}

/**
 * ======================================================
 * FILTER OPTIONS (staff list + status labels for dashboards)
 * ======================================================
 */
if ($action === 'filter_options') {
    $staff = [];
    $agents = [];
    $companies = [];
    $misCompanies = [];
    $viewerOpts = pcvc_application_report_viewer($conn);
    $staffSql = "
        SELECT
            id,
            first_name,
            last_name,
            COALESCE(
                NULLIF(TRIM(full_name), ''),
                TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))
            ) AS display_name,
            email,
            phone_number
        FROM admins
        WHERE " . pcvc_sql_assignable_application_owner_condition();
    if (($viewerOpts['scope'] ?? '') === 'own' && ($viewerOpts['account_type'] ?? '') === 'company') {
        if (!function_exists('pcvc_company_member_admin_ids_sql') && is_file(__DIR__ . '/../helpers/company_view_as.php')) {
            require_once __DIR__ . '/../helpers/company_view_as.php';
        }
        $cid = (int) ($viewerOpts['id'] ?? 0);
        $inList = function_exists('pcvc_company_member_admin_ids_sql')
            ? pcvc_company_member_admin_ids_sql($conn, $cid)
            : (string) max(0, $cid);
        $staffSql .= ' AND id IN (' . $inList . ')';
    }
    $staffSql .= ' ORDER BY last_name ASC, first_name ASC, id ASC';
    $res = $conn->query($staffSql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $label = trim((string) ($row['display_name'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
            }
            $staff[] = [
                'id' => $id,
                'label' => $label !== '' ? $label : ('Staff #' . $id),
                'email' => trim((string) ($row['email'] ?? '')),
                'phone' => trim((string) ($row['phone_number'] ?? '')),
                'kind' => 'staff',
            ];
        }
    }

    if (($viewerOpts['scope'] ?? '') === 'all') {
        $companyMaps = pcvc_application_company_charge_maps($conn);
        foreach ($companyMaps['companies'] as $co) {
            $item = [
                'id' => (int) $co['id'],
                'label' => (string) $co['name'],
                'email' => (string) ($co['email'] ?? ''),
                'phone' => '',
                'kind' => (string) ($co['kind'] ?? 'company'),
            ];
            if (($co['kind'] ?? '') === 'mis_company') {
                $misCompanies[] = $item;
            } else {
                $companies[] = $item;
            }
        }
        $agentRes = $conn->query(
            "SELECT id,
                    COALESCE(NULLIF(TRIM(full_name), ''), TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')))) AS display_name,
                    email, phone_number
             FROM admins
             WHERE LOWER(TRIM(COALESCE(role,''))) = 'agent'
               AND LOWER(TRIM(COALESCE(account_type,''))) <> 'company'
               AND (company_name IS NULL OR TRIM(company_name) = '')
             ORDER BY last_name ASC, first_name ASC, id ASC"
        );
        if ($agentRes) {
            while ($row = $agentRes->fetch_assoc()) {
                $id = (int) ($row['id'] ?? 0);
                if ($id < 1) {
                    continue;
                }
                $label = trim((string) ($row['display_name'] ?? ''));
                $agents[] = [
                    'id' => $id,
                    'label' => $label !== '' ? $label : ('Agent #' . $id),
                    'email' => trim((string) ($row['email'] ?? '')),
                    'phone' => trim((string) ($row['phone_number'] ?? '')),
                    'kind' => 'agent',
                ];
            }
        }
    }

    $statuses = [];
    $labels = pcvc_application_status_labels();
    foreach (pcvc_application_status_priority() as $key) {
        $statuses[] = [
            'value' => $key,
            'label' => $labels[$key] ?? $key,
        ];
    }

    jsonResponse([
        'staff' => $staff,
        'agents' => $agents,
        'companies' => $companies,
        'mis_companies' => $misCompanies,
        'statuses' => $statuses,
    ]);
    exit;
}

/**
 * ======================================================
 * ADD STUDY CHOICE (staff/admin — append row + optional jobs + student email)
 * ======================================================
 */
if ($action === 'add_study_choice' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }

    $applicationId = (int) ($_POST['application_id'] ?? 0);
    $regionId = (int) ($_POST['region_id'] ?? 0);
    $universityId = (int) ($_POST['university_id'] ?? 0);
    $levelId = (int) ($_POST['program_level_id'] ?? 0);
    $programId = (int) ($_POST['program_id'] ?? 0);

    if ($applicationId <= 0) {
        jsonResponse('Invalid application id', false, 400);
    }
    pcvc_require_visible_application($conn, $applicationId);

    $stmt = $conn->prepare('SELECT id FROM student_applications WHERE id = ? LIMIT 1');
    if (!$stmt) {
        jsonResponse('Server error', false, 500);
    }
    $stmt->bind_param('i', $applicationId);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$exists) {
        jsonResponse('Application not found', false, 404);
    }

    $relErr = pcvc_validate_study_choice_relations($conn, $regionId, $universityId, $levelId, $programId);
    if ($relErr !== null) {
        jsonResponse($relErr, false, 422);
    }

    $ins = pcvc_try_insert_application_study_choice(
        $conn,
        $applicationId,
        $regionId,
        $universityId,
        $levelId,
        $programId
    );

    if (!$ins['inserted'] && !$ins['duplicate']) {
        $msg = isset($ins['error']) && $ins['error'] !== ''
            ? $ins['error']
            : 'Could not save study choice.';
        jsonResponse($msg, false, 500);
    }

    $jobsCreated = 0;
    $notified = false;

    if ($ins['inserted']) {
        $assigneeId = 0;
        $stAssign = $conn->prepare(
            'SELECT assigned_to_admin_id FROM student_applications WHERE id = ? LIMIT 1'
        );
        if ($stAssign) {
            $stAssign->bind_param('i', $applicationId);
            $stAssign->execute();
            $assignRow = $stAssign->get_result()->fetch_assoc();
            $stAssign->close();
            if ($assignRow && $assignRow['assigned_to_admin_id'] !== null && $assignRow['assigned_to_admin_id'] !== '') {
                $assigneeId = (int) $assignRow['assigned_to_admin_id'];
            }
        }
        if ($assigneeId > 0) {
            $jobsCreated = pcvc_ensure_assignment_jobs_for_application($conn, $applicationId, $assigneeId);
        }
        $notified = false;
    }

    $studyChoices = pcvc_fetch_study_choices_for_admin_view($conn, $applicationId);

    // Also scan for related universities when staff manually adds a choice
    $related = ['suggestions' => 0, 'emails' => 0, 'triggered' => false];
    if ($ins['inserted']) {
        try {
            $related = pcvc_process_related_university_suggestions($conn, $applicationId);
        } catch (Throwable $e) {
            $related = ['suggestions' => 0, 'emails' => 0, 'triggered' => false, 'error' => $e->getMessage()];
        }
    }

    jsonResponse([
        'study_choices' => $studyChoices,
        'study_choice_suggestions' => pcvc_fetch_study_choice_suggestions($conn, $applicationId, 'pending'),
        'jobs_created' => $jobsCreated,
        'duplicate' => (bool) $ins['duplicate'],
        'student_notified' => $notified,
        'related_suggestions' => $related,
        'message' => $ins['duplicate']
            ? 'This study choice is already listed for this application.'
            : ($ins['inserted'] ? 'Study choice added.' : ''),
    ]);
    exit;
}

/**
 * ======================================================
 * APPROVE / REJECT related program suggestions
 * ======================================================
 */
if ($action === 'approve_study_choice_suggestion' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }

    $suggestionId = (int) ($_POST['suggestion_id'] ?? 0);
    if ($suggestionId <= 0) {
        jsonResponse('Invalid suggestion id', false, 400);
    }

    $ownSt = $conn->prepare('SELECT application_id FROM application_study_choice_suggestions WHERE id = ? LIMIT 1');
    if ($ownSt) {
        $ownSt->bind_param('i', $suggestionId);
        $ownSt->execute();
        $ownRow = $ownSt->get_result()->fetch_assoc();
        $ownSt->close();
        pcvc_require_visible_application($conn, (int) ($ownRow['application_id'] ?? 0));
    }

    $notifyStudent = !isset($_POST['notify_student']) || (string) $_POST['notify_student'] !== '0';
    $out = pcvc_approve_study_choice_suggestion($conn, $suggestionId, $adminId, $notifyStudent);
    if (!$out['ok']) {
        jsonResponse($out['msg'], false, 422);
    }
    jsonResponse($out);
    exit;
}

if ($action === 'reject_study_choice_suggestion' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }

    $suggestionId = (int) ($_POST['suggestion_id'] ?? 0);
    if ($suggestionId <= 0) {
        jsonResponse('Invalid suggestion id', false, 400);
    }

    $ownSt = $conn->prepare('SELECT application_id FROM application_study_choice_suggestions WHERE id = ? LIMIT 1');
    $applicationId = 0;
    if ($ownSt) {
        $ownSt->bind_param('i', $suggestionId);
        $ownSt->execute();
        $ownRow = $ownSt->get_result()->fetch_assoc();
        $ownSt->close();
        $applicationId = (int) ($ownRow['application_id'] ?? 0);
        pcvc_require_visible_application($conn, $applicationId);
    }

    $out = pcvc_reject_study_choice_suggestion($conn, $suggestionId, $adminId);
    if (!$out['ok']) {
        jsonResponse($out['msg'], false, 422);
    }

    jsonResponse([
        'message' => $out['msg'],
        'suggestions' => $applicationId > 0
            ? pcvc_fetch_study_choice_suggestions($conn, $applicationId, 'pending')
            : [],
    ]);
    exit;
}

/**
 * ======================================================
 * REPLACE / UPLOAD APPLICATION DOCUMENT (all admins)
 * ======================================================
 */
if ($action === 'replace_document' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }

    $applicationId = (int) ($_POST['application_id'] ?? 0);
    $docKey        = trim((string) ($_POST['document_key'] ?? ''));
    if ($applicationId <= 0 || $docKey === '') {
        jsonResponse('Invalid request', false, 400);
    }
    pcvc_require_visible_application($conn, $applicationId);
    if (empty($_FILES['file'])) {
        jsonResponse('No file uploaded', false, 400);
    }

    $result = pcvc_app_replace_document($conn, $applicationId, $docKey, $_FILES['file']);
    if (!$result['ok']) {
        jsonResponse($result['error'] ?? 'Upload failed', false, 422);
    }

    jsonResponse([
        'path'      => $result['path'] ?? '',
        'documents' => pcvc_global_report_documents($conn, $applicationId, $result['documents'] ?? []),
        'message'   => 'Document saved.',
    ]);
    exit;
}

/**
 * ======================================================
 * NOTIFY STUDENT — MISSING DOCUMENTS (WhatsApp template + email)
 * ======================================================
 */
if ($action === 'notify_missing_documents' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }

    $applicationId = (int) ($_POST['application_id'] ?? 0);
    $rawKeys         = $_POST['missing_keys'] ?? [];
    if ($applicationId > 0) {
        pcvc_require_visible_application($conn, $applicationId);
    }
    if (is_string($rawKeys)) {
        $decoded = json_decode($rawKeys, true);
        $rawKeys = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $rawKeys)));
    }
    if (!is_array($rawKeys)) {
        $rawKeys = [];
    }
    $missingKeys     = array_values(array_filter(array_map('strval', $rawKeys)));
    $customNote      = trim((string) ($_POST['custom_note'] ?? ''));
    $customMessage   = trim((string) ($_POST['custom_message'] ?? ''));
    $overridePhone   = trim((string) ($_POST['override_phone'] ?? ''));
    $overrideEmail   = trim((string) ($_POST['override_email'] ?? ''));
    $sendWa          = !isset($_POST['send_whatsapp']) || $_POST['send_whatsapp'] === '1' || $_POST['send_whatsapp'] === 'true';
    $sendEm          = !isset($_POST['send_email']) || $_POST['send_email'] === '1' || $_POST['send_email'] === 'true';

    if ($applicationId <= 0) {
        jsonResponse('Invalid application id', false, 400);
    }

    $result = pcvc_app_notify_missing_documents(
        $conn,
        $applicationId,
        $missingKeys,
        $customNote,
        $sendWa,
        $sendEm,
        $overridePhone,
        $overrideEmail,
        $customMessage,
        $adminId
    );
    if (!$result['ok']) {
        jsonResponse([
            'error'    => $result['error'] ?? 'Send failed',
            'whatsapp' => $result['whatsapp'] ?? [],
            'email'    => $result['email'] ?? [],
        ], false, 422);
    }

    jsonResponse([
        'message'  => 'Notification sent.',
        'whatsapp' => $result['whatsapp'] ?? [],
        'email'    => $result['email'] ?? [],
    ]);
    exit;
}

/**
 * ======================================================
 * UPDATE ASSIGNED STAFF (superadmin or username Robert — Student Application Report)
 * ======================================================
 */
if ($action === 'update_assignment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/../helpers/staff_assignment_notify.php';
    require_once __DIR__ . '/../helpers/task_assignment_data.php';

    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }

    $stmtRole = $conn->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    if (!$stmtRole) {
        jsonResponse('Server error', false, 500);
    }
    $stmtRole->bind_param('i', $adminId);
    $stmtRole->execute();
    $roleRow = $stmtRole->get_result()->fetch_assoc();
    $stmtRole->close();

    if (!$roleRow) {
        jsonResponse('Unauthorized', false, 401);
    }

    if (!pcvc_can_assign_application_staff($conn)) {
        jsonResponse('Forbidden', false, 403);
    }

    $chkAssignCol = $conn->query("SHOW COLUMNS FROM student_applications LIKE 'assigned_to_admin_id'");
    if (!$chkAssignCol || $chkAssignCol->num_rows < 1) {
        jsonResponse('Assignment is not available in this database.', false, 400);
    }

    $applicationId = (int) ($_POST['application_id'] ?? 0);
    if ($applicationId <= 0) {
        jsonResponse('Invalid application id', false, 400);
    }

    $newAssigneeId = (int) ($_POST['assigned_to_admin_id'] ?? 0);

    if ($newAssigneeId > 0) {
        $stStaff = $conn->prepare(
            'SELECT id FROM admins WHERE id = ? AND ' . pcvc_sql_assignable_application_owner_condition() . ' LIMIT 1'
        );
        if (!$stStaff) {
            jsonResponse('Server error', false, 500);
        }
        $stStaff->bind_param('i', $newAssigneeId);
        $stStaff->execute();
        $stStaff->bind_result($staffRowId);
        $okStaff = $stStaff->fetch();
        $stStaff->close();
        if (!$okStaff || (int) $staffRowId !== $newAssigneeId) {
            jsonResponse('Selected assignee is not a valid staff or superadmin account.', false, 422);
        }
    }

    $stCur = $conn->prepare('SELECT assigned_to_admin_id FROM student_applications WHERE id = ? LIMIT 1');
    if (!$stCur) {
        jsonResponse('Server error', false, 500);
    }
    $stCur->bind_param('i', $applicationId);
    $stCur->execute();
    $curRow = $stCur->get_result()->fetch_assoc();
    $stCur->close();
    if (!$curRow) {
        jsonResponse('Application not found', false, 404);
    }

    $oldAssign = isset($curRow['assigned_to_admin_id']) && $curRow['assigned_to_admin_id'] !== null && $curRow['assigned_to_admin_id'] !== ''
        ? (int) $curRow['assigned_to_admin_id']
        : 0;

    if ($newAssigneeId !== $oldAssign) {
        if ($newAssigneeId > 0) {
            $upd = $conn->prepare('UPDATE student_applications SET assigned_to_admin_id = ? WHERE id = ? LIMIT 1');
            if (!$upd) {
                jsonResponse('Server error', false, 500);
            }
            $upd->bind_param('ii', $newAssigneeId, $applicationId);
            $upd->execute();
            $upd->close();
        } else {
            $upd = $conn->prepare('UPDATE student_applications SET assigned_to_admin_id = NULL WHERE id = ? LIMIT 1');
            if (!$upd) {
                jsonResponse('Server error', false, 500);
            }
            $upd->bind_param('i', $applicationId);
            $upd->execute();
            $upd->close();
        }

        // Keep linked self_registrations row in sync
        $srAssign = $newAssigneeId > 0 ? $newAssigneeId : null;
        $updSr = $conn->prepare('UPDATE self_registrations SET assigned_to_admin_id = ? WHERE student_application_id = ? LIMIT 1');
        if ($updSr) {
            $updSr->bind_param('ii', $srAssign, $applicationId);
            $updSr->execute();
            $updSr->close();
        }
    }

    $jobsCreated = 0;
    if ($oldAssign > 0 && $oldAssign !== $newAssigneeId) {
        pcvc_remove_incomplete_assignment_jobs($conn, $applicationId, $oldAssign);
    }
    if ($newAssigneeId > 0 && $newAssigneeId !== $oldAssign) {
        $jobsCreated = pcvc_ensure_assignment_jobs_for_application($conn, $applicationId, $newAssigneeId);
    }

    $notified = false;
    if ($newAssigneeId > 0 && $newAssigneeId !== $oldAssign) {
        $senderAdminLine = 'Admin #' . $adminId;
        $stFrom = $conn->prepare('SELECT id, first_name, last_name, full_name FROM admins WHERE id = ? LIMIT 1');
        if ($stFrom) {
            $stFrom->bind_param('i', $adminId);
            $stFrom->execute();
            $fromRow = $stFrom->get_result()->fetch_assoc();
            $stFrom->close();
            if ($fromRow) {
                $senderAdminLine = pcvc_task_monitor_staff_display_name($fromRow) . ' #' . $adminId;
            }
        }
        $companySenderLine = PCVC_COMPANY_DISPLAY_NAME . ' — ' . $senderAdminLine;
        pcvc_notify_assignee_reassigned_from_dashboard($conn, $applicationId, $newAssigneeId, $companySenderLine);
        $notified = true;
    }

    $assignDisplay = PCVC_DEFAULT_ASSIGNED_PERSON_LABEL;
    if ($newAssigneeId > 0) {
        $stNm = $conn->prepare(
            "SELECT COALESCE(NULLIF(TRIM(full_name),''), TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')))) AS nm FROM admins WHERE id = ? LIMIT 1"
        );
        if ($stNm) {
            $stNm->bind_param('i', $newAssigneeId);
            $stNm->execute();
            $nr = $stNm->get_result()->fetch_assoc();
            $stNm->close();
            $nm = trim((string) ($nr['nm'] ?? ''));
            $assignDisplay = $nm !== '' ? $nm : ('Staff #' . $newAssigneeId);
        }
    }

    jsonResponse([
        'application_id' => $applicationId,
        'assigned_to_admin_id' => $newAssigneeId,
        'assigned_display' => $assignDisplay,
        'notified' => $notified,
        'jobs_created' => $jobsCreated,
    ]);
    exit;
}

/**
 * ======================================================
 * TRANSFER A STUDENT — destinations / live search / move ownership
 * ======================================================
 */
if ($action === 'transfer_destinations' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../helpers/student_application_transfer.php';
    if (!pcvc_can_assign_application_staff($conn)) {
        jsonResponse('Forbidden', false, 403);
    }
    jsonResponse(pcvc_transfer_destination_groups($conn));
    exit;
}

if ($action === 'transfer_student_search' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../helpers/student_application_transfer.php';
    if (!pcvc_can_assign_application_staff($conn)) {
        jsonResponse('Forbidden', false, 403);
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    jsonResponse(['students' => pcvc_transfer_search_students($conn, $q, 30)]);
    exit;
}

if ($action === 'transfer_students' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/../helpers/student_application_transfer.php';
    if (!pcvc_can_assign_application_staff($conn)) {
        jsonResponse('Forbidden', false, 403);
    }

    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }

    $destinationAdminId = (int) ($_POST['destination_admin_id'] ?? 0);
    $rawIds = $_POST['application_ids'] ?? [];
    if (is_string($rawIds)) {
        $decoded = json_decode($rawIds, true);
        $rawIds = is_array($decoded) ? $decoded : (preg_split('/\s*,\s*/', $rawIds) ?: []);
    }
    if (!is_array($rawIds)) {
        $rawIds = [];
    }

    $result = pcvc_transfer_student_applications($conn, $rawIds, $destinationAdminId, $adminId);
    if (empty($result['ok'])) {
        $errMsg = trim((string) ($result['error'] ?? ''));
        jsonResponse($errMsg !== '' ? $errMsg : 'Transfer failed.', false, 422);
    }

    jsonResponse([
        'transferred' => $result['transferred'],
        'failed' => $result['failed'],
        'destination_label' => $result['destination_label'],
        'destination_kind' => $result['destination_kind'] ?? '',
        'count' => count($result['transferred']),
    ]);
    exit;
}

/**
 * ======================================================
 * SEARCH STUDENTS (superadmin — change recruiting agent from dashboard)
 * ======================================================
 */
if ($action === 'search_students_for_agent' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }
    $stmtRole = $conn->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    if (!$stmtRole) {
        jsonResponse('Server error', false, 500);
    }
    $stmtRole->bind_param('i', $adminId);
    $stmtRole->execute();
    $roleRow = $stmtRole->get_result()->fetch_assoc();
    $stmtRole->close();
    if (!$roleRow) {
        jsonResponse('Unauthorized', false, 401);
    }
    $dbRole = (string) ($roleRow['role'] ?? '');
    $sessionRole = (string) ($_SESSION['role'] ?? '');
    if (
        !pcvc_is_superadmin_role($dbRole)
        && !pcvc_is_superadmin_role($sessionRole)
    ) {
        jsonResponse('Forbidden', false, 403);
    }

    $q = trim((string) ($_GET['q'] ?? ''));
    if (strlen($q) < 2) {
        jsonResponse(['students' => []]);
        exit;
    }

    $like = '%' . $q . '%';
    $likeAppId = '%' . $q . '%';
    $sql = "
        SELECT
            sa.id,
            sa.application_id,
            sa.first_name,
            sa.last_name,
            sa.email,
            sa.agent_email,
            TRIM(CONCAT(COALESCE(sa.agent_first_name, ''), ' ', COALESCE(sa.agent_last_name, ''))) AS agent_name_display
        FROM student_applications sa
        WHERE
            sa.first_name LIKE ?
            OR sa.last_name LIKE ?
            OR sa.email LIKE ?
            OR TRIM(CONCAT(COALESCE(sa.first_name, ''), ' ', COALESCE(sa.last_name, ''))) LIKE ?
            OR CAST(sa.application_id AS CHAR) LIKE ?
        ORDER BY sa.id DESC
        LIMIT 25
    ";
    $st = $conn->prepare($sql);
    if (!$st) {
        jsonResponse('Server error', false, 500);
    }
    $st->bind_param('sssss', $like, $like, $like, $like, $likeAppId);
    $st->execute();
    $res = $st->get_result();
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $aid = trim((string) ($r['agent_name_display'] ?? ''));
        $em = trim((string) ($r['agent_email'] ?? ''));
        $curAgent = $aid !== '' ? $aid : ($em !== '' ? $em : '—');
        $rows[] = [
            'id' => (int) ($r['id'] ?? 0),
            'application_id' => $r['application_id'] ?? '',
            'first_name' => $r['first_name'] ?? '',
            'last_name' => $r['last_name'] ?? '',
            'email' => $r['email'] ?? '',
            'current_agent_label' => $curAgent,
            'current_agent_email' => $em,
        ];
    }
    $st->close();

    jsonResponse(['students' => $rows]);
    exit;
}

/**
 * ======================================================
 * UPDATE RECRUITING AGENT (superadmin — student_applications.agent_*)
 * ======================================================
 */
if ($action === 'update_recruiting_agent' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse('Unauthorized', false, 401);
    }
    $stmtRole = $conn->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    if (!$stmtRole) {
        jsonResponse('Server error', false, 500);
    }
    $stmtRole->bind_param('i', $adminId);
    $stmtRole->execute();
    $roleRow = $stmtRole->get_result()->fetch_assoc();
    $stmtRole->close();
    if (!$roleRow) {
        jsonResponse('Unauthorized', false, 401);
    }
    $dbRole = (string) ($roleRow['role'] ?? '');
    $sessionRole = (string) ($_SESSION['role'] ?? '');
    if (
        !pcvc_is_superadmin_role($dbRole)
        && !pcvc_is_superadmin_role($sessionRole)
    ) {
        jsonResponse('Forbidden', false, 403);
    }

    $applicationId = (int) ($_POST['application_id'] ?? 0);
    $newEmailNorm = strtolower(trim((string) ($_POST['agent_email'] ?? '')));
    if ($applicationId <= 0) {
        jsonResponse('Invalid application id', false, 400);
    }
    if ($newEmailNorm === '' || !filter_var($newEmailNorm, FILTER_VALIDATE_EMAIL)) {
        jsonResponse('Choose a valid agent email from the list.', false, 422);
    }

    $stA = $conn->prepare(
        'SELECT email, first_name, last_name FROM admins WHERE LOWER(TRIM(email)) = ? LIMIT 1'
    );
    if (!$stA) {
        jsonResponse('Server error', false, 500);
    }
    $stA->bind_param('s', $newEmailNorm);
    $stA->execute();
    $agentAdmin = $stA->get_result()->fetch_assoc();
    $stA->close();
    if (!$agentAdmin) {
        jsonResponse('That email is not a registered admin account. Pick an agent from the dropdown.', false, 422);
    }

    $agentEmailStore = trim((string) ($agentAdmin['email'] ?? ''));
    if ($agentEmailStore === '') {
        jsonResponse('Invalid agent record.', false, 422);
    }
    $fn = trim((string) ($agentAdmin['first_name'] ?? ''));
    $ln = trim((string) ($agentAdmin['last_name'] ?? ''));

    $stCheck = $conn->prepare('SELECT id FROM student_applications WHERE id = ? LIMIT 1');
    if (!$stCheck) {
        jsonResponse('Server error', false, 500);
    }
    $stCheck->bind_param('i', $applicationId);
    $stCheck->execute();
    $exists = (bool) $stCheck->get_result()->fetch_assoc();
    $stCheck->close();
    if (!$exists) {
        jsonResponse('Application not found.', false, 404);
    }

    $stU = $conn->prepare(
        'UPDATE student_applications SET agent_email = ?, agent_first_name = ?, agent_last_name = ? WHERE id = ? LIMIT 1'
    );
    if (!$stU) {
        jsonResponse('Server error', false, 500);
    }
    $stU->bind_param('sssi', $agentEmailStore, $fn, $ln, $applicationId);
    if (!$stU->execute()) {
        $err = $stU->error;
        $stU->close();
        jsonResponse('Update failed: ' . $err, false, 500);
    }
    $stU->close();

    jsonResponse([
        'application_id' => $applicationId,
        'agent_email' => $agentEmailStore,
        'agent_first_name' => $fn,
        'agent_last_name' => $ln,
    ]);
    exit;
}

/**
 * ======================================================
 * DELETE APPLICATION (superadmin only)
 * ======================================================
 */
if ($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId <= 0) {
        jsonResponse("Unauthorized", false, 401);
    }

    $stmtRole = $conn->prepare("SELECT role FROM admins WHERE id = ? LIMIT 1");
    if (!$stmtRole) {
        jsonResponse("Server error", false, 500);
    }
    $stmtRole->bind_param("i", $adminId);
    $stmtRole->execute();
    $roleRow = $stmtRole->get_result()->fetch_assoc();
    $stmtRole->close();

    if (!$roleRow) {
        jsonResponse("Unauthorized", false, 401);
    }

    $dbRole = (string) ($roleRow['role'] ?? '');
    $sessionRole = (string) ($_SESSION['role'] ?? '');
    if (
        !pcvc_is_superadmin_role($dbRole)
        && !pcvc_is_superadmin_role($sessionRole)
    ) {
        jsonResponse("Forbidden", false, 403);
    }

    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        jsonResponse("Invalid application id", false, 400);
    }

    /**
     * Force-delete application: clear all dependent rows (FK + application_id),
     * then parent. Uses INFORMATION_SCHEMA so new referencing tables do not
     * require code changes. FOREIGN_KEY_CHECKS disabled only for this operation.
     */
    $identOk = static function (string $name): bool {
        return (bool) preg_match('/^[A-Za-z0-9_]+$/', $name);
    };

    $conn->begin_transaction();

    try {
        if (!$conn->query("SET FOREIGN_KEY_CHECKS = 0")) {
            throw new Exception($conn->error);
        }

        $dbRes = $conn->query("SELECT DATABASE() AS dbname");
        $dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
        $schema = $dbRow['dbname'] ?? '';
        if ($schema === '') {
            throw new Exception("No database selected");
        }

        // 1) Every BASE TABLE column that formally references student_applications.id
        $fkSql = "
            SELECT DISTINCT k.TABLE_NAME, k.COLUMN_NAME
            FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
            INNER JOIN INFORMATION_SCHEMA.TABLES t
                ON k.TABLE_SCHEMA = t.TABLE_SCHEMA
                AND k.TABLE_NAME = t.TABLE_NAME
            WHERE k.TABLE_SCHEMA = ?
              AND k.REFERENCED_TABLE_NAME = 'student_applications'
              AND k.REFERENCED_COLUMN_NAME = 'id'
              AND t.TABLE_TYPE = 'BASE TABLE'
              AND k.TABLE_NAME <> 'student_applications'
        ";
        $fkStmt = $conn->prepare($fkSql);
        if (!$fkStmt) {
            throw new Exception($conn->error);
        }
        $fkStmt->bind_param("s", $schema);
        $fkStmt->execute();
        $fkRows = $fkStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $fkStmt->close();

        foreach ($fkRows as $row) {
            $t = $row['TABLE_NAME'];
            $c = $row['COLUMN_NAME'];
            if (!$identOk($t) || !$identOk($c)) {
                continue;
            }
            $sqlDel = "DELETE FROM `{$t}` WHERE `{$c}` = " . $id;
            if (!$conn->query($sqlDel)) {
                throw new Exception($conn->error . " ({$t}.{$c})");
            }
        }

        // 2) Any BASE TABLE with an application_id column (logical refs without FK)
        $colSql = "
            SELECT DISTINCT c.TABLE_NAME
            FROM INFORMATION_SCHEMA.COLUMNS c
            INNER JOIN INFORMATION_SCHEMA.TABLES t
                ON c.TABLE_SCHEMA = t.TABLE_SCHEMA
                AND c.TABLE_NAME = t.TABLE_NAME
            WHERE c.TABLE_SCHEMA = ?
              AND c.COLUMN_NAME = 'application_id'
              AND t.TABLE_TYPE = 'BASE TABLE'
              AND c.TABLE_NAME <> 'student_applications'
        ";
        $colStmt = $conn->prepare($colSql);
        if (!$colStmt) {
            throw new Exception($conn->error);
        }
        $colStmt->bind_param("s", $schema);
        $colStmt->execute();
        $colRows = $colStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $colStmt->close();

        foreach ($colRows as $row) {
            $t = $row['TABLE_NAME'];
            if (!$identOk($t)) {
                continue;
            }
            $sqlDel = "DELETE FROM `{$t}` WHERE `application_id` = " . $id;
            if (!$conn->query($sqlDel)) {
                throw new Exception($conn->error . " ({$t}.application_id)");
            }
        }

        // 3) Parent row
        $st = $conn->prepare("DELETE FROM student_applications WHERE id = ? LIMIT 1");
        if (!$st) {
            throw new Exception($conn->error);
        }
        $st->bind_param("i", $id);
        if (!$st->execute()) {
            throw new Exception($st->error);
        }
        if ($st->affected_rows === 0) {
            $st->close();
            throw new Exception("NOT_FOUND");
        }
        $st->close();

        $stUnlinkSr = $conn->prepare("UPDATE self_registrations SET student_application_id = NULL WHERE student_application_id = ?");
        if ($stUnlinkSr) {
            $stUnlinkSr->bind_param("i", $id);
            $stUnlinkSr->execute();
            $stUnlinkSr->close();
        }

        if (!$conn->query("SET FOREIGN_KEY_CHECKS = 1")) {
            throw new Exception($conn->error);
        }

        $conn->commit();
        jsonResponse(["deleted" => true, "id" => $id]);
    } catch (Throwable $e) {
        $conn->rollback();
        @ $conn->query("SET FOREIGN_KEY_CHECKS = 1");
        if ($e->getMessage() === "NOT_FOUND") {
            jsonResponse("Application not found", false, 404);
        }
        error_log("applications force delete failed: " . $e->getMessage());
        jsonResponse("Delete failed", false, 500);
    }

    exit;
}

/**
 * ======================================================
 * LIST APPLICATIONS (SIDEBAR)
 * ======================================================
 */
if ($action === 'list') {
    $reportViewer = pcvc_application_report_viewer($conn);
    if ($reportViewer['id'] < 1) {
        jsonResponse('Please sign in.', false, 401);
    }

    try {
        pcvc_self_reg_sync_all_submitted($conn);
    } catch (Throwable $e) {
        error_log('self-reg sync during applications list: ' . $e->getMessage());
    }

    $hasAssignedCol = false;
    $chkAssignCol = $conn->query("SHOW COLUMNS FROM student_applications LIKE 'assigned_to_admin_id'");
    if ($chkAssignCol && $chkAssignCol->num_rows > 0) {
        $hasAssignedCol = true;
    }

    $where  = [];
$types  = "";
$values = [];

/**
 * ======================================================
 * GLOBAL SEARCH (Student + University + Region + Country)
 * ======================================================
 */
if (!empty($_GET['q'])) {
    $q = '%' . trim($_GET['q']) . '%';

    // Search the student row itself (Applicants Management). Do not require study choices or documents.
    $where[] = "(
        sa.first_name LIKE ?
        OR sa.last_name LIKE ?
        OR sa.email LIKE ?
        OR sa.phone_number LIKE ?
        OR sa.application_id LIKE ?
        OR CONCAT(TRIM(COALESCE(sa.first_name,'')), ' ', TRIM(COALESCE(sa.last_name,''))) LIKE ?
    )";

    $types  .= "ssssss";
    $values = array_merge($values, [$q, $q, $q, $q, $q, $q]);
}

$studyFilters = [];
$studyTypes = '';
$studyValues = [];
if (!empty($_GET['region_id'])) {
    $studyFilters[] = 'ascx.region_id = ?';
    $studyTypes .= 'i';
    $studyValues[] = (int) $_GET['region_id'];
}
if (!empty($_GET['university_id'])) {
    $studyFilters[] = 'ascx.university_id = ?';
    $studyTypes .= 'i';
    $studyValues[] = (int) $_GET['university_id'];
}
if (!empty($_GET['program_level_id'])) {
    $studyFilters[] = 'ascx.program_level_id = ?';
    $studyTypes .= 'i';
    $studyValues[] = (int) $_GET['program_level_id'];
}

if (function_exists('pcvc_ensure_caq_column')) {
    pcvc_ensure_caq_column($conn);
}
if (function_exists('pcvc_ensure_application_created_by_column')) {
    pcvc_ensure_application_created_by_column($conn);
}

/** Apply assignment filters for viewers with the full report. */
if ($reportViewer['scope'] === 'all' && $hasAssignedCol && isset($_GET['assigned_to']) && (string)$_GET['assigned_to'] !== '') {
    $ato = trim((string)$_GET['assigned_to']);
    if ($ato === '-1') {
        $where[] = 'sa.assigned_to_admin_id IS NULL';
    } else {
        $aid = (int)$ato;
        if ($aid > 0) {
            $companyMapsForFilter = pcvc_application_company_charge_maps($conn);
            if (isset($companyMapsForFilter['companies'][$aid])) {
                if (!function_exists('pcvc_company_applications_where_sql') && is_file(__DIR__ . '/../helpers/company_view_as.php')) {
                    require_once __DIR__ . '/../helpers/company_view_as.php';
                }
                if (function_exists('pcvc_company_applications_where_sql')) {
                    $where[] = pcvc_company_applications_where_sql($conn, $aid, 'sa');
                } else {
                    $where[] = 'sa.assigned_to_admin_id = ?';
                    $types .= 'i';
                    $values[] = $aid;
                }
            } else {
                $where[] = 'sa.assigned_to_admin_id = ?';
                $types .= 'i';
                $values[] = $aid;
            }
        }
    }
}

$companyListScope = function_exists('pcvc_company_list_scope') ? pcvc_company_list_scope($conn) : null;
$isolateCompanyDir = pcvc_is_viewing_as_company()
    || (($reportViewer['account_type'] ?? '') === 'company');
if ($isolateCompanyDir && $companyListScope && !empty($companyListScope['apps_where'])) {
    $where[] = $companyListScope['apps_where'];
} elseif ($reportViewer['scope'] === 'own') {
    $ownId = (int) $reportViewer['id'];
    $ownEmail = strtolower(trim($reportViewer['email']));
    $ownParts = [];
    $memberIds = [$ownId];
    $memberIds = array_values(array_filter(array_map('intval', $memberIds), static fn(int $id): bool => $id > 0));
    if ($hasAssignedCol && $memberIds !== []) {
        $ownParts[] = 'sa.assigned_to_admin_id IN (' . implode(',', $memberIds) . ')';
    }
    if ($ownEmail !== '') {
        $ownParts[] = "LOWER(TRIM(COALESCE(sa.agent_email, ''))) = ?";
        $types .= 's';
        $values[] = $ownEmail;
    }
    $where[] = $ownParts !== [] ? '(' . implode(' OR ', $ownParts) . ')' : '1 = 0';
} elseif (!empty($_GET['agent_email'])) {
    $aeNorm = strtolower(trim((string) $_GET['agent_email']));
    if ($aeNorm !== '') {
        $where[] = 'LOWER(TRIM(COALESCE(sa.agent_email, \'\'))) = ?';
        $types .= 's';
        $values[] = $aeNorm;
    }
}

$allowedEffStatuses = pcvc_application_status_priority();
if (!empty($_GET['application_status']) && in_array((string)$_GET['application_status'], $allowedEffStatuses, true)) {
    $effExpr = pcvc_sql_case_effective_status('sa');
    $where[] = '(' . $effExpr . ') = ?';
    $types .= 's';
    $values[] = (string)$_GET['application_status'];
}

    /* Include incomplete applications and exclude empty autosave sessions. */
    $where[] = "(NULLIF(TRIM(sa.first_name), '') IS NOT NULL
        OR NULLIF(TRIM(sa.last_name), '') IS NOT NULL OR NULLIF(TRIM(sa.email), '') IS NOT NULL
        OR NULLIF(TRIM(sa.application_id), '') IS NOT NULL OR sa.submitted = 1)";

    $adminCols = [];
    $colRes = $conn->query('SHOW COLUMNS FROM admins');
    if ($colRes) {
        while ($col = $colRes->fetch_assoc()) {
            $adminCols[strtolower((string) ($col['Field'] ?? ''))] = true;
        }
        $colRes->free();
    }
    $hasAccountType = isset($adminCols['account_type']);
    $hasCompanyName = isset($adminCols['company_name']);

    $assignedSelectSql = $hasAssignedCol
        ? "MAX(sa.assigned_to_admin_id) AS assigned_to_admin_id,
        MAX(COALESCE(
            NULLIF(TRIM(assign_ast.full_name), ''),
            TRIM(CONCAT(COALESCE(assign_ast.first_name, ''), ' ', COALESCE(assign_ast.last_name, '')))
        )) AS assigned_person_name,
        MAX(assign_ast.email) AS assignee_email,
        MAX(assign_ast.role) AS assignee_role,
        " . ($hasAccountType ? "MAX(assign_ast.account_type) AS assignee_account_type" : "NULL AS assignee_account_type") . ",
        " . ($hasCompanyName ? "MAX(assign_ast.company_name) AS assignee_company_name" : "NULL AS assignee_company_name")
        : "NULL AS assigned_to_admin_id, NULL AS assigned_person_name, NULL AS assignee_email, NULL AS assignee_role, NULL AS assignee_account_type, NULL AS assignee_company_name";

    // ID-first: same directory as students-manage.php (includes incomplete / no documents).
    $idSql = 'SELECT sa.id FROM student_applications sa';
    if ($where) {
        $idSql .= ' WHERE ' . implode(' AND ', $where);
    }
    $matchedIds = [];
    try {
        $idStmt = $conn->prepare($idSql);
        if (!$idStmt) {
            throw new RuntimeException($conn->error ?: 'id prepare failed');
        }
        if ($values) {
            $idStmt->bind_param($types, ...$values);
        }
        $idStmt->execute();
        $idRes = $idStmt->get_result();
        while ($idRow = $idRes->fetch_assoc()) {
            $mid = (int) ($idRow['id'] ?? 0);
            if ($mid > 0) {
                $matchedIds[] = $mid;
            }
        }
        $idStmt->close();
    } catch (Throwable $e) {
        error_log('applications list id query failed: ' . $e->getMessage());
        jsonResponse('Could not load applications', false, 500);
    }

    if ($matchedIds === []) {
        jsonResponse([], true, 200, [
            'scope' => $reportViewer['scope'],
            'group_by_agent' => $reportViewer['scope'] === 'all',
        ]);
    }

    $where = ['sa.id IN (' . implode(',', array_map('intval', $matchedIds)) . ')'];
    $types = '';
    $values = [];
    if ($studyFilters) {
        $where = array_merge($where, $studyFilters);
        $types .= $studyTypes;
        $values = array_merge($values, $studyValues);
    }

    $assignedJoinSql = $hasAssignedCol
        ? "LEFT JOIN admins assign_ast ON assign_ast.id = sa.assigned_to_admin_id
"
        : "";

    $agentAdminSelectSql = "MAX(agent_admin.role) AS agent_admin_role,\n        "
        . ($hasAccountType ? "MAX(agent_admin.account_type) AS agent_account_type" : "NULL AS agent_account_type")
        . ",\n        "
        . ($hasCompanyName ? "MAX(agent_admin.company_name) AS agent_company_name" : "NULL AS agent_company_name");
    $agentAdminJoinSql = "LEFT JOIN admins agent_admin ON LOWER(TRIM(agent_admin.email)) = LOWER(TRIM(sa.agent_email))\n";

    $maxEffSql = pcvc_sql_max_effective_status('sa');

    $activityFields = [
        'updated_at' => ['student_applications', 'updated_at', 'sa.updated_at'],
        'document_activity_at' => ['global_document_attachments', 'attached_at',
            '(SELECT MAX(gda.attached_at) FROM global_document_attachments gda WHERE gda.application_id = sa.id AND gda.is_duplicate = 0)'],
        'study_activity_at' => ['application_study_choices', 'created_at',
            '(SELECT MAX(choice_activity.created_at) FROM application_study_choices choice_activity WHERE choice_activity.application_id = sa.id)'],
        'job_activity_at' => ['job_list', 'completed_at',
            '(SELECT MAX(COALESCE(journey.completed_at, journey.created_at)) FROM job_list journey WHERE journey.application_id = sa.id)'],
        'payment_activity_at' => ['application_payments', 'paid_at',
            "(SELECT MAX(payment.paid_at) FROM application_payments payment WHERE payment.application_id = sa.id AND payment.source_table = 'student_applications')"],
    ];
    $availableActivityFields = [];
    $activityColumns = $conn->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME, COLUMN_NAME) IN (
            ('student_applications', 'updated_at'), ('global_document_attachments', 'attached_at'),
            ('application_study_choices', 'created_at'), ('job_list', 'completed_at'), ('application_payments', 'paid_at')
        )");
    foreach ($activityColumns as $column) {
        $availableActivityFields[$column['TABLE_NAME'] . '.' . $column['COLUMN_NAME']] = true;
    }
    $activitySelect = [];
    foreach ($activityFields as $alias => [$table, $column, $expression]) {
        $activitySelect[] = (isset($availableActivityFields[$table . '.' . $column]) ? $expression : 'NULL') . ' AS ' . $alias;
    }
    $activitySelectSql = implode(",\n        ", $activitySelect);

$sql = "
    SELECT
        sa.id,
        sa.application_id,
        sa.first_name,
        sa.last_name,
        sa.email,
        sa.phone_number,
        sa.created_at,
        {$activitySelectSql},
        sa.is_read,
        MAX(sa.incomplete_app) AS incomplete_app,
        MAX(sa.agent_email) AS agent_email,
        MAX(sa.agent_first_name) AS agent_first_name,
        MAX(sa.agent_last_name) AS agent_last_name,
        {$agentAdminSelectSql},
        {$assignedSelectSql},
        {$maxEffSql} AS effective_status,

    -- aggregated sidebar info (ONE row per application)
GROUP_CONCAT(DISTINCT u.name ORDER BY u.name SEPARATOR ' · ') AS universities,
GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ' · ') AS regions,
COALESCE(NULLIF(GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ' · '), ''), NULLIF(MAX(sa.destination), '')) AS countries,
MAX(sa.self_registration_id) AS self_registration_id


    FROM student_applications sa

    {$assignedJoinSql}
    {$agentAdminJoinSql}
    LEFT JOIN application_study_choices ascx
        ON ascx.application_id = sa.id

    LEFT JOIN universities u
        ON u.id = ascx.university_id

    LEFT JOIN regions r
        ON r.id = ascx.region_id

    LEFT JOIN countries c
        ON c.id = u.country_id
";

if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}

$sql .= "
    GROUP BY sa.id
";


    $rows = [];
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException($conn->error ?: 'prepare failed');
        }
        if ($values) {
            $stmt->bind_param($types, ...$values);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('applications list query failed: ' . $e->getMessage());
        $idIn = implode(',', array_map('intval', $matchedIds));
        $sql2 = "SELECT sa.id, sa.application_id, sa.first_name, sa.last_name, sa.email, sa.phone_number,
                    sa.created_at, {$activitySelectSql}, sa.is_read, IFNULL(sa.incomplete_app, 0) AS incomplete_app,
                    sa.agent_email, sa.agent_first_name, sa.agent_last_name
                 FROM student_applications sa
                 WHERE sa.id IN ({$idIn})";
        if ($studyFilters) {
            jsonResponse('Could not load filtered applications', false, 500);
        }
        $res2 = @$conn->query($sql2);
        $rows = $res2 ? $res2->fetch_all(MYSQLI_ASSOC) : [];
        if ($res2) {
            $res2->free();
        }
    }
$companyMaps = ($reportViewer['scope'] ?? '') === 'all'
    ? pcvc_application_company_charge_maps($conn)
    : null;

$data = array_map(function ($r) use ($companyMaps) {
    $charge = pcvc_application_charge_from_row($r, $companyMaps);
    $assignRaw = trim((string) ($r['assigned_person_name'] ?? ''));
    if ($assignRaw === '' && in_array((string) ($charge['kind'] ?? ''), ['company', 'mis_company'], true)) {
        $assignRaw = trim((string) ($charge['name'] ?? ''));
    }
    $assignDisplay = $assignRaw !== ''
        ? $assignRaw
        : PCVC_DEFAULT_ASSIGNED_PERSON_LABEL;
    $activity = [
        'documents' => $r['document_activity_at'] ?? '',
        'study' => $r['study_activity_at'] ?? '',
        'job' => $r['job_activity_at'] ?? '',
        'payment' => $r['payment_activity_at'] ?? '',
        'created' => $r['created_at'] ?? '',
        'updated' => $r['updated_at'] ?? '',
    ];
    $latestActivity = max($activity);
    $activityKind = $latestActivity !== '' ? array_search($latestActivity, $activity, true) : 'created';

    return [
        "id" => (int)$r["id"],
        "application_id" => $r["application_id"],

        "bio" => [
            "first_name" => $r["first_name"],
            "last_name"  => $r["last_name"],
            "email"      => $r["email"]
        ],

       "study" => [
    "universities" => ($r["universities"] ?? null) ?: null,
    "regions"      => ($r["regions"] ?? null) ?: null,
    "countries"    => ($r["countries"] ?? null) ?: null
],


        "meta" => [
            "created_at" => pcvc_mysql_utc_to_iso8601_z($r["created_at"] ?? null) ?? ($r["created_at"] ?? null),
            "activity_at" => pcvc_mysql_utc_to_iso8601_z($latestActivity),
            "activity_kind" => $activityKind,
            "is_read"    => (bool)$r["is_read"],
            "assigned_display" => $assignDisplay,
            "effective_status" => isset($r["effective_status"]) && $r["effective_status"] !== null && $r["effective_status"] !== ''
                ? (string)$r["effective_status"]
                : ((int) ($r['incomplete_app'] ?? 0) === 1 ? 'incomplete_app' : null),
            "incomplete" => (int) ($r['incomplete_app'] ?? 0) === 1,
        ],
        "agent" => [
            "email" => trim((string) ($r["agent_email"] ?? '')),
            "first_name" => trim((string) ($r["agent_first_name"] ?? '')),
            "last_name" => trim((string) ($r["agent_last_name"] ?? '')),
        ],
        "charge" => $charge,
    ];
}, $rows);
usort($data, static fn(array $a, array $b): int =>
    strcmp($b['meta']['activity_at'] ?? '', $a['meta']['activity_at'] ?? '') ?: $b['id'] <=> $a['id']);

jsonResponse($data, true, 200, [
    'scope' => $reportViewer['scope'],
    'group_by_agent' => $reportViewer['scope'] === 'all',
]);
exit;



}

/**
 * ======================================================
 * VIEW FULL APPLICATION (ALL TABLES)
 * ======================================================
 */
if ($action === 'view' && !empty($_GET['id'])) {

    $id = (int)$_GET['id'];
    pcvc_require_visible_application($conn, $id);

    // Preserve the activity timestamp when the report marks an application as read.
    $stmt = $conn->prepare("UPDATE student_applications SET is_read = 1, updated_at = updated_at WHERE id = ? AND COALESCE(is_read, 0) = 0");
    $stmt->bind_param("i", $id);
    $stmt->execute();

    // Jobs are created when a superadmin assigns the application (not on view).
    $jobsCreated = 0;

    /**
     * ==================================================
     * MAIN APPLICATION (SAFE COUNTRY RESOLUTION)
     * ==================================================
     */
    pcvc_app_ensure_document_columns($conn);

    $stmt = $conn->prepare("
        SELECT
            sa.*,

            -- SAFE: works if stored as name OR id
            COALESCE(cb.name, sa.country_of_birth)   AS birth_country_name,
            COALESCE(nat.name, sa.nationality)       AS nationality_name,
            COALESCE(pic.name, sa.previous_institution_country) AS prev_country_name

        FROM student_applications sa
        LEFT JOIN countries cb
            ON cb.id = sa.country_of_birth OR cb.name = sa.country_of_birth
        LEFT JOIN countries nat
            ON nat.id = sa.nationality OR nat.name = sa.nationality
        LEFT JOIN countries pic
            ON pic.id = sa.previous_institution_country
            OR pic.name = sa.previous_institution_country
        WHERE sa.id = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $id);
    $stmt->execute();

    $app = $stmt->get_result()->fetch_assoc();

    if (!$app) {
        jsonResponse("Application not found", false, 404);
    }

    /**
     * ==================================================
     * STUDY CHOICES
     * ==================================================
     */
    $stmt = $conn->prepare("
        SELECT
            r.name  AS region,
            u.name  AS university,
            c.name  AS university_country,
            pl.name AS program_level,
            pl.abbreviation AS program_level_abbr,
            p.program_name AS program
        FROM application_study_choices ascx
        JOIN universities u    ON u.id = ascx.university_id
        JOIN regions r         ON r.id = ascx.region_id
        JOIN program_levels pl ON pl.id = ascx.program_level_id
        JOIN programs p        ON p.id = ascx.program_id
        LEFT JOIN countries c  ON c.id = u.country_id
        WHERE ascx.application_id = ?
    ");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $studyChoices = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $studyChoiceSuggestions = [];
    try {
        $studyChoiceSuggestions = pcvc_fetch_study_choice_suggestions($conn, $id, 'pending');
    } catch (Throwable $e) {
        $studyChoiceSuggestions = [];
    }

    /**
     * ==================================================
     * DOCUMENTS
     * ==================================================
     */
    $docPayload = pcvc_app_documents_for_view($app);
    $docPayload['items'] = pcvc_global_report_documents($conn, (int)$app['id'], $docPayload['items']);
    $documents  = [
        "masters_certificate"         => $app['masters_certificate'] ?? null,
        "masters_transcripts"         => json_decode($app['masters_transcripts'] ?? "[]", true),
        "bachelors_degree"            => $app['bachelors_degree'] ?? null,
        "degree_transcripts"          => json_decode($app['degree_transcripts'] ?? "[]", true),
        "high_school_degree"          => $app['high_school_degree'],
        "secondary_school_reports"    => json_decode($app['secondary_school_reports'] ?? "[]", true),
        "advanced_level_certificates" => $app['advanced_level_certificates'] ?? null,
        "cv_resume"                   => $app['cv_resume'],
        "passport"                    => $app['valid_passport'],
        "birth_certificate"           => $app['birth_certificate'],
        "personal_statement"          => $app['personal_statement'],
        "recommendation_letters"      => $app['recommendation_letters'],
        "english_certificate"         => $app['english_certificate'],
        "payment_proof"               => $app['payment_proof']
    ];

    /**
     * ==================================================
     * SUPERADMIN DELETE (same rules as action=delete)
     * ==================================================
     */
    $canDeleteApplicationMeta = false;
    $adminId = 0;
    if (!empty($_SESSION['id'])) {
        $adminId = (int) $_SESSION['id'];
    } elseif (!empty($_SESSION['admin_id'])) {
        $adminId = (int) $_SESSION['admin_id'];
    }
    if ($adminId > 0) {
            $stmtRole = $conn->prepare("SELECT role FROM admins WHERE id = ? LIMIT 1");
            if ($stmtRole) {
                $stmtRole->bind_param("i", $adminId);
                $stmtRole->execute();
                $roleRow = $stmtRole->get_result()->fetch_assoc();
                $stmtRole->close();
                $dbRole = $roleRow ? (string) ($roleRow['role'] ?? '') : '';
                $sessionRole = (string) ($_SESSION['role'] ?? '');
                $canDeleteApplicationMeta =
                    pcvc_is_superadmin_role($dbRole)
                    || pcvc_is_superadmin_role($sessionRole);
            }
    }

    $hasAssignColForMeta = false;
    $chkAm = $conn->query("SHOW COLUMNS FROM student_applications LIKE 'assigned_to_admin_id'");
    if ($chkAm && $chkAm->num_rows > 0) {
        $hasAssignColForMeta = true;
    }
    $assignMetaId = 0;
    $assignMetaDisplay = PCVC_DEFAULT_ASSIGNED_PERSON_LABEL;
    if ($hasAssignColForMeta) {
        $rawAm = $app['assigned_to_admin_id'] ?? null;
        if ($rawAm !== null && (int) $rawAm > 0) {
            $assignMetaId = (int) $rawAm;
            $stNm = $conn->prepare(
                "SELECT COALESCE(NULLIF(TRIM(full_name),''), TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')))) AS nm FROM admins WHERE id = ? LIMIT 1"
            );
            if ($stNm) {
                $stNm->bind_param('i', $assignMetaId);
                $stNm->execute();
                $nr = $stNm->get_result()->fetch_assoc();
                $stNm->close();
                $nm = trim((string) ($nr['nm'] ?? ''));
                $assignMetaDisplay = $nm !== '' ? $nm : ('Staff #' . $assignMetaId);
            }
        }
    }
    $canEditAssignmentMeta = $hasAssignColForMeta && pcvc_can_assign_application_staff($conn);

    /**
     * ==================================================
     * FINAL RESPONSE (JS SAFE)
     * ==================================================
     */
    jsonResponse([
        "bio" => [
            "first_name" => $app['first_name'],
            "last_name"  => $app['last_name'],
            "gender"     => $app['gender'],
            "dob"        => $app['dob'],
            "email"      => $app['email'],
            "phone"      => trim($app['area_code'] . " " . $app['phone_number']),
            "nationality"=> $app['nationality_name'],
            "country_of_birth" => $app['birth_country_name'],
            "passport_number"  => $app['passport_number'],
            "national_id"      => $app['student_national_id']
        ],

        "address" => [
            "line1" => $app['address_line1'],
            "line2" => $app['address_line2'],
            "city"  => $app['city'],
            "state" => $app['state_province'],
            "postal_code" => $app['postal_code']
        ],

        "parents" => [
            "father" => trim($app['father_first_name'] . " " . $app['father_last_name']),
            "mother" => trim($app['mother_first_name'] . " " . $app['mother_last_name'])
        ],

        "emergency" => [
            "name"  => trim($app['emergency_first_name'] . " " . $app['emergency_last_name']),
            "email" => $app['emergency_email'],
            "phone" => trim($app['emergency_area_code'] . " " . $app['emergency_phone_number']),
            "relationship" => $app['emergency_relationship']
        ],

        "education" => [
            "institution" => $app['previous_institution_name'],
            "city"        => $app['previous_institution_city'],
            "country"     => $app['prev_country_name'],
            "start_date"  => $app['previous_study_start'],
            "graduation"  => $app['previous_study_graduation'],
            "language"    => $app['language_of_instruction'],
            "study_gap"   => $app['study_gap'],
            "study_gap_details" => $app['study_gap_details']
        ],

        "study_choices" => $studyChoices,
        "study_choice_suggestions" => $studyChoiceSuggestions,
        "agent" => [
            "name"  => trim($app['agent_first_name'] . " " . $app['agent_last_name']),
            "email" => $app['agent_email']
        ],
        "documents" => $documents,
        "document_items" => $docPayload['items'],

        "status" => [
            "submitted" => (bool)$app['submitted'],
            "admit"     => (bool)$app['admit'],
            "visa_scheduled" => (bool)$app['visa_scheduled'],
            "visa_approved"  => (bool)$app['visa_approved'],
            "enrolled" => (bool)$app['enrolled'],
            "denied"   => (bool)$app['deny'],
            "paid"     => (bool)$app['app_paid']
        ],

     "meta" => [
    "application_id" => $app['application_id'],
    "created_at" => pcvc_mysql_utc_to_iso8601_z($app['created_at'] ?? null) ?? ($app['created_at'] ?? null),
    "updated_at" => pcvc_mysql_utc_to_iso8601_z($app['updated_at'] ?? null) ?? ($app['updated_at'] ?? null),
    "is_read"    => 1,
    "jobs_created" => $jobsCreated, // 👈 ADD THIS
    "can_delete_application" => $canDeleteApplicationMeta,
    "can_edit_assignment" => $canEditAssignmentMeta,
    "assigned_to_admin_id" => $assignMetaId,
    "assigned_display" => $assignMetaDisplay,
]

    ]);
}
/**
 * ======================================================
 * APPLICATION JOURNEY (TRACK EVERYTHING)
 * ======================================================
 */
if ($action === 'journey' && !empty($_GET['id'])) {

    $applicationId = (int)$_GET['id'];
    pcvc_require_visible_application($conn, $applicationId);

    $stmt = $conn->prepare("
        SELECT
            jl.id,
            jl.status,
            jl.created_at,
            jl.is_auto_created,

            u.name AS university_name,
            p.platform_name,
            a.full_name AS admin_name

        FROM job_list jl

        LEFT JOIN universities u
            ON u.id = jl.university_id

        LEFT JOIN platforms p
            ON p.id = jl.platform_id

        LEFT JOIN admins a
            ON a.id = jl.admin_id

        WHERE jl.application_id = ?
        ORDER BY jl.created_at ASC
    ");

    $stmt->bind_param("i", $applicationId);
    $stmt->execute();

    $jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $jobs = array_map(static function (array $row): array {
        if (array_key_exists('created_at', $row)) {
            $iso = pcvc_mysql_utc_to_iso8601_z($row['created_at'] !== null ? (string) $row['created_at'] : null);
            if ($iso !== null) {
                $row['created_at'] = $iso;
            }
        }
        return $row;
    }, $jobs);

    jsonResponse($jobs);
    exit;
}
/**
 * ======================================================
 * UNIVERSITY → KOREA CHECK (AUTHORITATIVE)
 * South Korea country_id = 61
 * ======================================================
 */
if ($action === 'university_country' && !empty($_GET['university_id'])) {

    $universityId = (int) $_GET['university_id'];

    $stmt = $conn->prepare("
        SELECT
            u.country_id
        FROM universities u
        WHERE u.id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $universityId);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();

    $countryId = isset($row['country_id']) ? (int) $row['country_id'] : null;

    jsonResponse([
        "country_id" => $countryId,
        "is_korea"   => ($countryId === 61)
    ]);

    exit;
}


/**
 * ======================================================
 * FALLBACK
 * ======================================================
 */
jsonResponse("Invalid request", false, 400);
