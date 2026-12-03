<?php
declare(strict_types=1);

require_once __DIR__ . '/role.php';

/**
 * Destinations for "Transfer a student": staff, agents, inline companies, independent MIS companies.
 *
 * @return array{
 *   staff:list<array<string,mixed>>,
 *   agents:list<array<string,mixed>>,
 *   companies:list<array<string,mixed>>,
 *   mis_companies:list<array<string,mixed>>
 * }
 */
function pcvc_transfer_destination_groups(mysqli $conn): array
{
    $groups = [
        'staff' => [],
        'agents' => [],
        'companies' => [],
        'mis_companies' => [],
    ];

    $misLinked = [];
    if (is_file(__DIR__ . '/company_mis_instances.php')) {
        require_once __DIR__ . '/company_mis_instances.php';
        if (function_exists('pcvc_company_mis_ensure_schema')) {
            pcvc_company_mis_ensure_schema($conn);
        }
        $misRes = $conn->query(
            "SELECT id, slug, company_name, public_url, linked_admin_id, status
             FROM company_mis_instances
             WHERE status = 'active' AND linked_admin_id IS NOT NULL AND linked_admin_id > 0
             ORDER BY company_name ASC, id ASC"
        );
        if ($misRes) {
            while ($row = $misRes->fetch_assoc()) {
                $adminId = (int) ($row['linked_admin_id'] ?? 0);
                if ($adminId < 1) {
                    continue;
                }
                $misLinked[$adminId] = true;
                $groups['mis_companies'][] = [
                    'id' => $adminId,
                    'label' => trim((string) ($row['company_name'] ?? '')) !== ''
                        ? trim((string) $row['company_name'])
                        : ('MIS #' . (int) $row['id']),
                    'email' => '',
                    'phone' => '',
                    'kind' => 'mis_company',
                    'mis_slug' => (string) ($row['slug'] ?? ''),
                    'mis_url' => (string) ($row['public_url'] ?? ''),
                ];
            }
        }
    }

    $hasAccountType = false;
    $chk = @$conn->query("SHOW COLUMNS FROM admins LIKE 'account_type'");
    if ($chk && $chk->num_rows > 0) {
        $hasAccountType = true;
    }
    if ($chk) {
        $chk->free();
    }

    $sql = "
        SELECT
            id,
            role,
            " . ($hasAccountType ? 'account_type,' : "'personal' AS account_type,") . "
            company_name,
            email,
            phone_number,
            COALESCE(
                NULLIF(TRIM(full_name), ''),
                TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))
            ) AS display_name,
            first_name,
            last_name
        FROM admins
        WHERE id > 0
          AND (
            " . pcvc_sql_assignable_application_owner_condition() . "
            OR LOWER(TRIM(COALESCE(role, ''))) = 'agent'
            OR " . ($hasAccountType ? "LOWER(TRIM(COALESCE(account_type, ''))) = 'company'" : '0') . "
            OR (company_name IS NOT NULL AND TRIM(company_name) <> '')
          )
        ORDER BY company_name ASC, last_name ASC, first_name ASC, id ASC
    ";
    $res = $conn->query($sql);
    if (!$res) {
        return $groups;
    }

    while ($row = $res->fetch_assoc()) {
        $id = (int) ($row['id'] ?? 0);
        if ($id < 1) {
            continue;
        }
        $role = (string) ($row['role'] ?? '');
        $accountType = strtolower(trim((string) ($row['account_type'] ?? 'personal')));
        $company = trim((string) ($row['company_name'] ?? ''));
        $label = trim((string) ($row['display_name'] ?? ''));
        if ($label === '') {
            $label = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
        }
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        $phone = trim((string) ($row['phone_number'] ?? ''));

        $item = [
            'id' => $id,
            'label' => $label !== '' ? $label : ('Account #' . $id),
            'email' => $email,
            'phone' => $phone,
            'company_name' => $company,
        ];

        $isCompany = $accountType === 'company' || ($company !== '' && pcvc_is_agent_role($role));
        if ($isCompany) {
            if (isset($misLinked[$id])) {
                foreach ($groups['mis_companies'] as &$misItem) {
                    if ((int) $misItem['id'] === $id) {
                        if ($email !== '') {
                            $misItem['email'] = $email;
                        }
                        if ($phone !== '') {
                            $misItem['phone'] = $phone;
                        }
                        if ($company !== '') {
                            $misItem['label'] = $company;
                        }
                    }
                }
                unset($misItem);
                continue;
            }
            $item['kind'] = 'company';
            $item['label'] = $company !== '' ? $company : $item['label'];
            $groups['companies'][] = $item;
            continue;
        }

        if (pcvc_is_agent_role($role)) {
            $item['kind'] = 'agent';
            $groups['agents'][] = $item;
            continue;
        }

        $item['kind'] = 'staff';
        $groups['staff'][] = $item;
    }

    return $groups;
}

/**
 * Live search of main student applications for transfer selection.
 *
 * @return list<array<string,mixed>>
 */
function pcvc_transfer_search_students(mysqli $conn, string $query, int $limit = 25): array
{
    $query = trim($query);
    $limit = max(5, min(50, $limit));
    $rows = [];

    $sql = "
        SELECT
            sa.id,
            sa.first_name,
            sa.last_name,
            sa.email,
            sa.phone_number,
            sa.agent_email,
            sa.assigned_to_admin_id,
            sa.application_date,
            sa.created_at,
            COALESCE(
                NULLIF(TRIM(assign_a.full_name), ''),
                TRIM(CONCAT(COALESCE(assign_a.first_name, ''), ' ', COALESCE(assign_a.last_name, ''))),
                NULLIF(TRIM(assign_a.company_name), '')
            ) AS assigned_name
        FROM student_applications sa
        LEFT JOIN admins assign_a ON assign_a.id = sa.assigned_to_admin_id
    ";
    $types = '';
    $params = [];
    if ($query !== '') {
        $like = '%' . $query . '%';
        $sql .= " WHERE (
            sa.first_name LIKE ?
            OR sa.last_name LIKE ?
            OR sa.email LIKE ?
            OR sa.phone_number LIKE ?
            OR CONCAT(COALESCE(sa.first_name,''), ' ', COALESCE(sa.last_name,'')) LIKE ?
            OR CAST(sa.id AS CHAR) = ?
        )";
        $types = 'ssssss';
        $params = [$like, $like, $like, $like, $like, $query];
    }
    $sql .= ' ORDER BY sa.id DESC LIMIT ' . (int) $limit;

    if ($types !== '') {
        $st = $conn->prepare($sql);
        if (!$st) {
            return [];
        }
        $st->bind_param($types, ...$params);
        $st->execute();
        $res = $st->get_result();
    } else {
        $res = $conn->query($sql);
    }
    if (!$res) {
        return [];
    }

    while ($row = $res->fetch_assoc()) {
        $id = (int) ($row['id'] ?? 0);
        if ($id < 1) {
            continue;
        }
        $name = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
        $assigned = trim((string) ($row['assigned_name'] ?? ''));
        if ($assigned === '') {
            $assigned = defined('PCVC_DEFAULT_ASSIGNED_PERSON_LABEL')
                ? PCVC_DEFAULT_ASSIGNED_PERSON_LABEL
                : 'Parrot Canada';
        }
        $rows[] = [
            'id' => $id,
            'name' => $name !== '' ? $name : ('Application #' . $id),
            'email' => strtolower(trim((string) ($row['email'] ?? ''))),
            'phone' => trim((string) ($row['phone_number'] ?? '')),
            'assigned_display' => $assigned,
            'assigned_to_admin_id' => (int) ($row['assigned_to_admin_id'] ?? 0),
            'created_at' => (string) ($row['created_at'] ?? $row['application_date'] ?? ''),
        ];
    }
    if (isset($st) && $st instanceof mysqli_stmt) {
        $st->close();
    }

    return $rows;
}

/**
 * @return array{ok:bool, error?:string, kind?:string, label?:string, email?:string, first_name?:string, last_name?:string}
 */
function pcvc_transfer_resolve_destination(mysqli $conn, int $destinationAdminId): array
{
    if ($destinationAdminId < 1) {
        return ['ok' => false, 'error' => 'Choose a destination.'];
    }

    $groups = pcvc_transfer_destination_groups($conn);
    foreach (['staff', 'agents', 'companies', 'mis_companies'] as $groupKey) {
        foreach ($groups[$groupKey] as $item) {
            if ((int) ($item['id'] ?? 0) === $destinationAdminId) {
                $st = $conn->prepare(
                    "SELECT id, first_name, last_name, email, company_name, role, account_type,
                            COALESCE(NULLIF(TRIM(full_name),''), TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')))) AS display_name
                     FROM admins WHERE id = ? LIMIT 1"
                );
                if (!$st) {
                    return ['ok' => false, 'error' => 'Server error resolving destination.'];
                }
                $st->bind_param('i', $destinationAdminId);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
                if (!$row) {
                    return ['ok' => false, 'error' => 'Destination account was not found.'];
                }

                return [
                    'ok' => true,
                    'kind' => (string) ($item['kind'] ?? $groupKey),
                    'label' => (string) ($item['label'] ?? $row['display_name'] ?? ('Account #' . $destinationAdminId)),
                    'email' => strtolower(trim((string) ($row['email'] ?? ''))),
                    'first_name' => trim((string) ($row['first_name'] ?? '')),
                    'last_name' => trim((string) ($row['last_name'] ?? '')),
                ];
            }
        }
    }

    return ['ok' => false, 'error' => 'Selected destination is not allowed for transfer.'];
}

/**
 * Move applications to a new owner and detach them from the previous owner.
 *
 * @param list<int> $applicationIds
 * @return array{ok:bool, error?:string, transferred:list<int>, failed:list<array{id:int,error:string}>, destination_label:string}
 */
function pcvc_transfer_student_applications(
    mysqli $conn,
    array $applicationIds,
    int $destinationAdminId,
    int $actorAdminId
): array {
    require_once __DIR__ . '/task_assignment_data.php';
    require_once __DIR__ . '/staff_assignment_notify.php';
    require_once __DIR__ . '/mail_smtp.php';
    if (is_file(__DIR__ . '/../includes/company_branding.php')) {
        require_once __DIR__ . '/../includes/company_branding.php';
    }

    $dest = pcvc_transfer_resolve_destination($conn, $destinationAdminId);
    if (empty($dest['ok'])) {
        return [
            'ok' => false,
            'error' => (string) ($dest['error'] ?? 'Invalid destination.'),
            'transferred' => [],
            'failed' => [],
            'destination_label' => '',
        ];
    }

    $ids = [];
    foreach ($applicationIds as $rawId) {
        $id = (int) $rawId;
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    if ($ids === []) {
        return [
            'ok' => false,
            'error' => 'Select at least one student application.',
            'transferred' => [],
            'failed' => [],
            'destination_label' => (string) $dest['label'],
        ];
    }

    $transferred = [];
    $failed = [];
    $destEmail = (string) ($dest['email'] ?? '');
    $destFirst = (string) ($dest['first_name'] ?? '');
    $destLast = (string) ($dest['last_name'] ?? '');
    $destLabel = (string) ($dest['label'] ?? '');
    $destKind = (string) ($dest['kind'] ?? '');

    foreach ($ids as $applicationId) {
        $st = $conn->prepare(
            'SELECT id, assigned_to_admin_id, first_name, last_name, email, agent_email
             FROM student_applications WHERE id = ? LIMIT 1'
        );
        if (!$st) {
            $failed[] = ['id' => $applicationId, 'error' => 'Could not load application.'];
            continue;
        }
        $st->bind_param('i', $applicationId);
        $st->execute();
        $app = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$app) {
            $failed[] = ['id' => $applicationId, 'error' => 'Application not found.'];
            continue;
        }

        $oldAssign = isset($app['assigned_to_admin_id']) && $app['assigned_to_admin_id'] !== null && $app['assigned_to_admin_id'] !== ''
            ? (int) $app['assigned_to_admin_id']
            : 0;

        $upd = $conn->prepare(
            'UPDATE student_applications
             SET assigned_to_admin_id = ?,
                 agent_email = ?,
                 agent_first_name = ?,
                 agent_last_name = ?
             WHERE id = ?
             LIMIT 1'
        );
        if (!$upd) {
            $failed[] = ['id' => $applicationId, 'error' => 'Could not update application.'];
            continue;
        }
        $upd->bind_param('isssi', $destinationAdminId, $destEmail, $destFirst, $destLast, $applicationId);
        if (!$upd->execute()) {
            $upd->close();
            $failed[] = ['id' => $applicationId, 'error' => 'Update failed.'];
            continue;
        }
        $upd->close();

        if ($oldAssign > 0 && $oldAssign !== $destinationAdminId) {
            pcvc_remove_incomplete_assignment_jobs($conn, $applicationId, $oldAssign);
        }
        if ($destKind === 'staff' && $destinationAdminId !== $oldAssign) {
            pcvc_ensure_assignment_jobs_for_application($conn, $applicationId, $destinationAdminId);
        }

        if ($destKind === 'staff' && $destinationAdminId !== $oldAssign) {
            $sender = 'Admin #' . $actorAdminId;
            $stFrom = $conn->prepare('SELECT id, first_name, last_name, full_name FROM admins WHERE id = ? LIMIT 1');
            if ($stFrom) {
                $stFrom->bind_param('i', $actorAdminId);
                $stFrom->execute();
                $fromRow = $stFrom->get_result()->fetch_assoc();
                $stFrom->close();
                if ($fromRow && function_exists('pcvc_task_monitor_staff_display_name')) {
                    $sender = pcvc_task_monitor_staff_display_name($fromRow) . ' #' . $actorAdminId;
                }
            }
            $companySenderLine = (defined('PCVC_COMPANY_DISPLAY_NAME') ? PCVC_COMPANY_DISPLAY_NAME : 'Parrot Canada')
                . ' — ' . $sender;
            pcvc_notify_assignee_reassigned_from_dashboard($conn, $applicationId, $destinationAdminId, $companySenderLine);
        } elseif ($destEmail !== '' && filter_var($destEmail, FILTER_VALIDATE_EMAIL) && $destinationAdminId !== $oldAssign) {
            $studentName = trim((string) ($app['first_name'] ?? '') . ' ' . (string) ($app['last_name'] ?? ''));
            $studentEmail = trim((string) ($app['email'] ?? ''));
            $body = '<div style="font-family:Arial,sans-serif;color:#111;line-height:1.5">'
                . '<p>Hello ' . htmlspecialchars($destLabel, ENT_QUOTES, 'UTF-8') . ',</p>'
                . '<p>A student application was transferred to you in the MIS.</p>'
                . '<p><strong>Student:</strong> ' . htmlspecialchars($studentName !== '' ? $studentName : ('#' . $applicationId), ENT_QUOTES, 'UTF-8') . '<br>'
                . '<strong>Email:</strong> ' . htmlspecialchars($studentEmail, ENT_QUOTES, 'UTF-8') . '<br>'
                . '<strong>Application ID:</strong> ' . (int) $applicationId . '</p>'
                . '<p>Open the Student Application Report to continue.</p></div>';
            @sendSMTPMail(
                $destEmail,
                'Student application transferred — ' . ($studentName !== '' ? $studentName : ('#' . $applicationId)),
                $body
            );
        }

        $transferred[] = $applicationId;
    }

    $sync = null;
    if ($transferred !== [] && $destKind === 'mis_company') {
        require_once __DIR__ . '/company_mis_transfer_sync.php';
        $sync = pcvc_company_mis_sync_transferred_apps(
            $conn,
            $transferred,
            $destinationAdminId,
            $destEmail
        );
        if (is_array($sync) && empty($sync['ok']) && empty($sync['skipped'])) {
            $failed[] = [
                'id' => 0,
                'error' => 'Transferred on HQ, but company MIS sync failed: '
                    . (string) ($sync['error'] ?? 'unknown error'),
            ];
        }
    }

    return [
        'ok' => $transferred !== [],
        'error' => $transferred === [] ? 'No applications were transferred.' : '',
        'transferred' => $transferred,
        'failed' => $failed,
        'destination_label' => $destLabel,
        'destination_kind' => $destKind,
        'company_mis_sync' => $sync,
    ];
}
