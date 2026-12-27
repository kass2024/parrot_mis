<?php
declare(strict_types=1);

require_once __DIR__ . '/role.php';
require_once __DIR__ . '/env_load.php';

function pcvc_wfsp_h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function pcvc_wfsp_ensure_schema(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS weekly_focus_study_platforms (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            sort_order INT NOT NULL DEFAULT 0,
            portal_channel VARCHAR(255) NOT NULL DEFAULT '',
            institutions TEXT NULL,
            person_in_charge TEXT NULL,
            focused_this_week TEXT NULL,
            week_start DATE NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_sort_order (sort_order),
            KEY idx_week_start (week_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $conn->query(
        "CREATE TABLE IF NOT EXISTS weekly_focus_study_platform_updates (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            updated_by_admin_id INT UNSIGNED DEFAULT NULL,
            updated_by_name VARCHAR(255) NOT NULL DEFAULT '',
            week_start DATE NULL,
            change_summary TEXT NULL,
            email_sent INT NOT NULL DEFAULT 0,
            email_failed INT NOT NULL DEFAULT 0,
            whatsapp_sent INT NOT NULL DEFAULT 0,
            whatsapp_failed INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    try {
        $weekCol = $conn->query("SHOW COLUMNS FROM weekly_focus_study_platforms LIKE 'week_start'");
        if ($weekCol && $weekCol->num_rows === 0) {
            $conn->query('ALTER TABLE weekly_focus_study_platforms ADD COLUMN week_start DATE NULL AFTER focused_this_week, ADD KEY idx_week_start (week_start)');
        }
        $updateWeekCol = $conn->query("SHOW COLUMNS FROM weekly_focus_study_platform_updates LIKE 'week_start'");
        if ($updateWeekCol && $updateWeekCol->num_rows === 0) {
            $conn->query('ALTER TABLE weekly_focus_study_platform_updates ADD COLUMN week_start DATE NULL AFTER updated_by_name');
        }
        $personCol = $conn->query("SHOW COLUMNS FROM weekly_focus_study_platforms LIKE 'person_in_charge'");
        $personType = $personCol ? strtolower((string) ($personCol->fetch_assoc()['Type'] ?? '')) : '';
        if ($personType !== '' && !str_contains($personType, 'text')) {
            $conn->query('ALTER TABLE weekly_focus_study_platforms MODIFY person_in_charge TEXT NULL');
        }
    } catch (Throwable $e) {
        error_log('[weekly_focus] schema upgrade: ' . $e->getMessage());
    }
}

function pcvc_wfsp_seed_rows(): array
{
    $seedFile = dirname(__DIR__) . '/storage/weekly-focus-seed.php';
    return is_file($seedFile) ? require $seedFile : [];
}

/** Monday of the week containing $date, in Kigali time. */
function pcvc_wfsp_week_start(?string $date = null): string
{
    $tz = new DateTimeZone('Africa/Kigali');
    try {
        $dt = $date !== null && $date !== ''
            ? new DateTimeImmutable($date, $tz)
            : new DateTimeImmutable('now', $tz);
    } catch (Throwable $e) {
        $dt = new DateTimeImmutable('now', $tz);
    }
    $dow = (int) $dt->format('N');
    return $dt->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
}

function pcvc_wfsp_week_label(string $weekStart): string
{
    $tz = new DateTimeZone('Africa/Kigali');
    $start = new DateTimeImmutable($weekStart, $tz);
    $end = $start->modify('+6 days');
    return $start->format('j M Y') . ' – ' . $end->format('j M Y');
}

function pcvc_wfsp_valid_week(?string $week): string
{
    if ($week !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $week)) {
        return pcvc_wfsp_week_start($week);
    }
    return pcvc_wfsp_week_start();
}

function pcvc_wfsp_count_week(mysqli $conn, string $weekStart): int
{
    $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM weekly_focus_study_platforms WHERE week_start = ?');
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('s', $weekStart);
    $stmt->execute();
    $n = (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
    return $n;
}

function pcvc_wfsp_insert_rows(mysqli $conn, string $weekStart, array $rows): void
{
    $stmt = $conn->prepare(
        'INSERT INTO weekly_focus_study_platforms
            (sort_order, portal_channel, institutions, person_in_charge, focused_this_week, week_start)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        return;
    }
    foreach (array_values($rows) as $i => $row) {
        $order = $i + 1;
        $portal = (string) ($row['portal_channel'] ?? $row[0] ?? '');
        $inst = (string) ($row['institutions'] ?? $row[1] ?? '');
        $person = (string) ($row['person_in_charge'] ?? $row[2] ?? '');
        $focus = (string) ($row['focused_this_week'] ?? $row[3] ?? '');
        $stmt->bind_param('isssss', $order, $portal, $inst, $person, $focus, $weekStart);
        $stmt->execute();
    }
    $stmt->close();
}

function pcvc_wfsp_seed_if_empty(mysqli $conn): void
{
    pcvc_wfsp_ensure_schema($conn);
    $current = pcvc_wfsp_week_start();
    $escapedCurrent = $conn->real_escape_string($current);
    $conn->query("UPDATE weekly_focus_study_platforms SET week_start = '{$escapedCurrent}' WHERE week_start IS NULL");

    $res = $conn->query('SELECT COUNT(*) AS n FROM weekly_focus_study_platforms');
    $count = $res ? (int) ($res->fetch_assoc()['n'] ?? 0) : 0;
    if ($count === 0) {
        pcvc_wfsp_insert_rows($conn, $current, pcvc_wfsp_seed_rows());
        return;
    }

    // Only one weekly plan is kept. When a new week starts, the existing list moves forward to it.
    if (pcvc_wfsp_count_week($conn, $current) === 0) {
        $sourceRes = $conn->query(
            'SELECT week_start
             FROM weekly_focus_study_platforms
             WHERE week_start IS NOT NULL
             ORDER BY week_start DESC
             LIMIT 1'
        );
        $source = $sourceRes ? (string) ($sourceRes->fetch_assoc()['week_start'] ?? '') : '';
        if ($source !== '') {
            $escapedSource = $conn->real_escape_string($source);
            $conn->query("UPDATE weekly_focus_study_platforms SET week_start = '{$escapedCurrent}' WHERE week_start = '{$escapedSource}'");
        }
    }
    $conn->query("DELETE FROM weekly_focus_study_platforms WHERE week_start IS NULL OR week_start <> '{$escapedCurrent}'");
}

/** Collapse repeated focus values such as "Yes / Yes / Yes" into one "Yes". */
function pcvc_wfsp_normalize_focus(string $focus): string
{
    $focus = trim($focus);
    if ($focus === '') {
        return '';
    }
    $parts = preg_split('/\s*(?:\r\n|\r|\n|\/)\s*/u', $focus) ?: [];
    $unique = [];
    $seen = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        $key = mb_strtolower($part);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $unique[] = $part;
    }
    return implode(' / ', $unique);
}

function pcvc_wfsp_focus_rank(string $focus): int
{
    $trimmed = strtolower(ltrim($focus));
    if (str_starts_with($trimmed, 'yes')) {
        return 0;
    }
    if (str_starts_with($trimmed, 'no')) {
        return 1;
    }
    return 2;
}

/** Yes rows first, then No, then rows where the focus is not set. Order inside each group is kept. */
function pcvc_wfsp_sort_rows(array $rows): array
{
    $indexed = [];
    foreach (array_values($rows) as $i => $row) {
        $indexed[] = [
            'rank' => pcvc_wfsp_focus_rank((string) ($row['focused_this_week'] ?? '')),
            'index' => $i,
            'row' => $row,
        ];
    }
    usort($indexed, static function (array $a, array $b): int {
        if ($a['rank'] !== $b['rank']) {
            return $a['rank'] <=> $b['rank'];
        }
        return $a['index'] <=> $b['index'];
    });
    return array_map(static fn (array $item): array => $item['row'], $indexed);
}

/**
 * Group rows by Person In Charge. Rows inside each group are ordered Yes, No, then Not set.
 * Groups are ordered by their highest focus priority (Yes groups first, then No, then Not set),
 * then alphabetically; Unassigned comes last within the same priority.
 *
 * @return list<array{person:string,rows:array,rank:int}>
 */
function pcvc_wfsp_group_rows_by_person(array $rows): array
{
    $groups = [];
    foreach ($rows as $index => $row) {
        $person = trim((string) ($row['person_in_charge'] ?? ''));
        $person = trim(preg_replace('/\s+/u', ' ', $person) ?? $person);
        $key = $person === '' ? '__unassigned__' : mb_strtolower($person);
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'person' => $person === '' ? 'Unassigned' : $person,
                'rows' => [],
                'rank' => 3,
            ];
        }
        $groups[$key]['rows'][$index] = $row;
    }
    foreach ($groups as &$group) {
        $indexed = [];
        foreach ($group['rows'] as $index => $row) {
            $indexed[] = [
                'rank' => pcvc_wfsp_focus_rank((string) ($row['focused_this_week'] ?? '')),
                'index' => $index,
                'row' => $row,
            ];
        }
        usort($indexed, static function (array $a, array $b): int {
            return $a['rank'] <=> $b['rank'] ?: $a['index'] <=> $b['index'];
        });
        $sortedRows = [];
        foreach ($indexed as $item) {
            $sortedRows[$item['index']] = $item['row'];
        }
        $group['rows'] = $sortedRows;
        $group['rank'] = $indexed[0]['rank'] ?? 3;
    }
    unset($group);
    uasort($groups, static function (array $a, array $b): int {
        if ($a['rank'] !== $b['rank']) {
            return $a['rank'] <=> $b['rank'];
        }
        if ($a['person'] === 'Unassigned' && $b['person'] !== 'Unassigned') {
            return 1;
        }
        if ($b['person'] === 'Unassigned' && $a['person'] !== 'Unassigned') {
            return -1;
        }
        return strcasecmp($a['person'], $b['person']);
    });
    return array_values($groups);
}

/**
 * Sections ordered by focus priority: all Yes first, then all No, then all Not set.
 * Inside each section, rows are grouped by Person In Charge (alphabetical, Unassigned last).
 *
 * @return list<array{rank:int,status:string,label:string,platforms:int,groups:list<array{person:string,rows:array}>}>
 */
function pcvc_wfsp_group_rows_by_status_person(array $rows): array
{
    $labels = [
        0 => ['status' => 'Yes', 'label' => 'Yes — Focused this week'],
        1 => ['status' => 'No', 'label' => 'No — Not focused this week'],
        2 => ['status' => 'Not set', 'label' => 'Not set'],
    ];
    $sections = [];
    foreach ([0, 1, 2] as $rank) {
        $personGroups = [];
        $platforms = 0;
        foreach ($rows as $index => $row) {
            if (pcvc_wfsp_focus_rank((string) ($row['focused_this_week'] ?? '')) !== $rank) {
                continue;
            }
            $platforms++;
            $person = trim((string) ($row['person_in_charge'] ?? ''));
            $person = trim(preg_replace('/\s+/u', ' ', $person) ?? $person);
            $key = $person === '' ? '__unassigned__' : mb_strtolower($person);
            if (!isset($personGroups[$key])) {
                $personGroups[$key] = [
                    'person' => $person === '' ? 'Unassigned' : $person,
                    'rows' => [],
                ];
            }
            $personGroups[$key]['rows'][$index] = $row;
        }
        if ($personGroups === []) {
            continue;
        }
        uasort($personGroups, static function (array $a, array $b): int {
            if ($a['person'] === 'Unassigned' && $b['person'] !== 'Unassigned') {
                return 1;
            }
            if ($b['person'] === 'Unassigned' && $a['person'] !== 'Unassigned') {
                return -1;
            }
            return strcasecmp($a['person'], $b['person']);
        });
        $sections[] = [
            'rank' => $rank,
            'status' => $labels[$rank]['status'],
            'label' => $labels[$rank]['label'],
            'platforms' => $platforms,
            'groups' => array_values($personGroups),
        ];
    }
    return $sections;
}

function pcvc_wfsp_fetch_week(mysqli $conn, string $weekStart): array
{
    $rows = [];
    $stmt = $conn->prepare(
        'SELECT id, sort_order, portal_channel, institutions, person_in_charge, focused_this_week, week_start
         FROM weekly_focus_study_platforms
         WHERE week_start = ?
         ORDER BY sort_order ASC, id ASC'
    );
    if (!$stmt) {
        return $rows;
    }
    $stmt->bind_param('s', $weekStart);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $row['focused_this_week'] = pcvc_wfsp_normalize_focus((string) ($row['focused_this_week'] ?? ''));
        $rows[] = $row;
    }
    $stmt->close();
    return pcvc_wfsp_sort_rows($rows);
}

function pcvc_wfsp_load_rows(mysqli $conn, ?string $weekStart = null): array
{
    pcvc_wfsp_seed_if_empty($conn);
    $weekStart = pcvc_wfsp_valid_week($weekStart);
    $rows = pcvc_wfsp_fetch_week($conn, $weekStart);
    if ($rows !== []) {
        return $rows;
    }

    // A week that has not been saved yet, including a future week, opens with the latest earlier list as a starting plan.
    $stmt = $conn->prepare(
        'SELECT MAX(week_start) AS source_week
         FROM weekly_focus_study_platforms
         WHERE week_start IS NOT NULL AND week_start < ?'
    );
    $source = '';
    if ($stmt) {
        $stmt->bind_param('s', $weekStart);
        $stmt->execute();
        $source = (string) ($stmt->get_result()->fetch_assoc()['source_week'] ?? '');
        $stmt->close();
    }
    if ($source === '') {
        $res = $conn->query(
            'SELECT MIN(week_start) AS source_week FROM weekly_focus_study_platforms WHERE week_start IS NOT NULL'
        );
        $source = $res ? (string) ($res->fetch_assoc()['source_week'] ?? '') : '';
    }
    return $source !== '' ? pcvc_wfsp_fetch_week($conn, $source) : [];
}

function pcvc_wfsp_week_is_saved(mysqli $conn, string $weekStart): bool
{
    return pcvc_wfsp_count_week($conn, pcvc_wfsp_valid_week($weekStart)) > 0;
}

function pcvc_wfsp_available_weeks(mysqli $conn): array
{
    pcvc_wfsp_seed_if_empty($conn);
    $weeks = [pcvc_wfsp_week_start()];
    $cursor = new DateTimeImmutable(pcvc_wfsp_week_start(), new DateTimeZone('Africa/Kigali'));
    for ($i = 1; $i <= 12; $i++) {
        $weeks[] = $cursor->modify('+' . $i . ' weeks')->format('Y-m-d');
    }
    for ($i = 1; $i <= 4; $i++) {
        $weeks[] = $cursor->modify('-' . $i . ' weeks')->format('Y-m-d');
    }
    $res = $conn->query(
        'SELECT DISTINCT week_start FROM weekly_focus_study_platforms
         WHERE week_start IS NOT NULL
         ORDER BY week_start DESC'
    );
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $weeks[] = (string) $row['week_start'];
        }
    }
    $weeks = array_values(array_unique($weeks));
    rsort($weeks);
    return $weeks;
}

function pcvc_wfsp_last_update(mysqli $conn, ?string $weekStart = null): ?array
{
    pcvc_wfsp_ensure_schema($conn);
    if ($weekStart !== null) {
        $stmt = $conn->prepare(
            'SELECT updated_by_name, change_summary, email_sent, email_failed, whatsapp_sent, whatsapp_failed, created_at
             FROM weekly_focus_study_platform_updates
             WHERE week_start = ? OR week_start IS NULL
             ORDER BY id DESC LIMIT 1'
        );
        if ($stmt) {
            $stmt->bind_param('s', $weekStart);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ?: null;
        }
    }
    $res = $conn->query(
        'SELECT updated_by_name, change_summary, email_sent, email_failed, whatsapp_sent, whatsapp_failed, created_at
         FROM weekly_focus_study_platform_updates
         ORDER BY id DESC LIMIT 1'
    );
    $row = $res ? $res->fetch_assoc() : null;
    return $row ?: null;
}

function pcvc_wfsp_admin_name(array $row): string
{
    $name = trim((string) ($row['full_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
    }
    if ($name === '') {
        $name = trim((string) ($row['username'] ?? ''));
    }
    return $name !== '' ? $name : 'Staff';
}

function pcvc_wfsp_can_view(mysqli $conn, int $adminId): bool
{
    if ($adminId < 1) {
        return false;
    }
    $stmt = $conn->prepare('SELECT role, account_type, parent_company_admin_id FROM admins WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return false;
    }
    if (function_exists('pcvc_is_agent_role') && pcvc_is_agent_role((string) ($row['role'] ?? ''))) {
        return false;
    }
        if (strtolower(trim((string) ($row['account_type'] ?? ''))) === 'company') {
        return false;
    }
    if ((int) ($row['parent_company_admin_id'] ?? 0) > 0) {
        return false;
    }
    if (stripos((string) ($row['role'] ?? ''), 'university') !== false) {
        return false;
    }
    return true;
}

function pcvc_wfsp_can_edit(mysqli $conn, int $adminId): bool
{
    if (!pcvc_wfsp_can_view($conn, $adminId)) {
        return false;
    }
    $stmt = $conn->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? pcvc_is_superadmin_role((string) ($row['role'] ?? '')) : false;
}

/** Internal staff who should receive update notifications. */
function pcvc_wfsp_notification_recipients(mysqli $conn, int $excludeAdminId): array
{
    require_once __DIR__ . '/attendance_whatsapp_notify.php';
    xander_load_env_file();

    $sql = "SELECT id, username, first_name, last_name, full_name, email, phone_number, role, position,
                   account_type, account_status, parent_company_admin_id
            FROM admins
            ORDER BY id ASC";
    $res = $conn->query($sql);
    if (!$res) {
        return [];
    }

    $defaultCc = trim(xander_env_get('WHATSAPP_DEFAULT_COUNTRY_CODE')) ?: '250';
    $eligible = [];
    $agentEmails = [];
    $agentPhones = [];
    while ($row = $res->fetch_assoc()) {
        $role = (string) ($row['role'] ?? '');
        // Older partner accounts also use this spelling of representative.
        $position = str_ireplace('represantive', 'representative', trim((string) ($row['position'] ?? '')));
        $agentAccount = pcvc_is_agent_role($role)
            || ($position !== '' && pcvc_application_report_position_is_agent($position))
            || strtolower(trim((string) ($row['account_type'] ?? ''))) === 'company'
            || (int) ($row['parent_company_admin_id'] ?? 0) > 0;

        $email = strtolower(trim((string) ($row['email'] ?? '')));
        $phone = xander_format_phone_for_whatsapp_e164(pcvc_admin_resolve_whatsapp_phone($row), $defaultCc);
        if ($agentAccount) {
            if ($email !== '') {
                $agentEmails[$email] = true;
            }
            if ($phone !== null && $phone !== '') {
                $agentPhones[$phone] = true;
            }
            continue;
        }

        $status = strtolower(trim((string) ($row['account_status'] ?? '')));
        if ((int) $row['id'] === $excludeAdminId || stripos($role, 'university') !== false
            || in_array($status, ['inactive', 'disabled', 'suspended', 'rejected', 'blocked'], true)) {
            continue;
        }
        $eligible[] = [$row, $email, $phone];
    }

    $out = [];
    foreach ($eligible as [$row, $email, $phone]) {
        $row['notify_email'] = !isset($agentEmails[$email]);
        $row['notify_whatsapp'] = $phone === null || !isset($agentPhones[$phone]);
        if ($row['notify_email'] || $row['notify_whatsapp']) {
            $out[] = $row;
        }
    }
    return $out;
}

function pcvc_wfsp_name_key(string $value): string
{
    $value = mb_strtolower(trim($value));
    $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

function pcvc_wfsp_split_people(string $value): array
{
    $parts = preg_split('/\s*(?:\/|,|&|\n|;|\+)\s*/u', $value) ?: [];
    $out = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part !== '') {
            $out[] = $part;
        }
    }
    return $out;
}

/** Active internal staff, plus accounts already named as person in charge. */
function pcvc_wfsp_staff_choices(mysqli $conn, array $assignedValues = []): array
{
    pcvc_wfsp_ensure_schema($conn);
    $assignedTokens = [];
    foreach ($assignedValues as $value) {
        foreach (pcvc_wfsp_split_people((string) $value) as $token) {
            $assignedTokens[pcvc_wfsp_name_key($token)] = $token;
        }
    }
    $stored = $conn->query("SELECT DISTINCT person_in_charge FROM weekly_focus_study_platforms WHERE person_in_charge IS NOT NULL AND person_in_charge <> ''");
    if ($stored) {
        while ($row = $stored->fetch_assoc()) {
            foreach (pcvc_wfsp_split_people((string) $row['person_in_charge']) as $token) {
                $assignedTokens[pcvc_wfsp_name_key($token)] = $token;
            }
        }
    }

    $accounts = [];
    $res = $conn->query(
        'SELECT id, username, first_name, last_name, full_name, role, account_type, account_status, parent_company_admin_id
         FROM admins ORDER BY full_name, first_name, id'
    );
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $accounts[] = $row;
        }
    }

    $staff = [];
    foreach ($accounts as $row) {
        $role = strtolower(trim((string) ($row['role'] ?? '')));
        if (function_exists('pcvc_is_agent_role') && pcvc_is_agent_role($role)) {
            $internal = false;
        } elseif (strtolower(trim((string) ($row['account_type'] ?? ''))) === 'company') {
            $internal = false;
        } elseif ((int) ($row['parent_company_admin_id'] ?? 0) > 0) {
            $internal = false;
        } elseif (stripos($role, 'university') !== false) {
            $internal = false;
        } else {
            $internal = true;
        }
        $status = strtolower(trim((string) ($row['account_status'] ?? '')));
        $active = !in_array($status, ['inactive', 'disabled', 'suspended', 'rejected', 'blocked', 'pending'], true);

        $name = preg_replace('/\s+/u', ' ', pcvc_wfsp_admin_name($row)) ?? pcvc_wfsp_admin_name($row);
        $aliases = [
            pcvc_wfsp_name_key($name),
            pcvc_wfsp_name_key((string) ($row['username'] ?? '')),
            pcvc_wfsp_name_key((string) ($row['first_name'] ?? '')),
            pcvc_wfsp_name_key((string) ($row['last_name'] ?? '')),
        ];
        foreach (preg_split('/\s+/u', pcvc_wfsp_name_key($name)) ?: [] as $word) {
            if (mb_strlen($word) >= 3) {
                $aliases[] = $word;
            }
        }
        $aliases = array_values(array_unique(array_filter($aliases, static fn ($a) => $a !== '')));

        $matchesAssigned = false;
        foreach ($aliases as $alias) {
            if (isset($assignedTokens[$alias])) {
                $matchesAssigned = true;
                break;
            }
        }

        if ((!$internal || !$active) && !$matchesAssigned) {
            continue;
        }
        if (!$internal && stripos($role, 'university') !== false) {
            continue;
        }

        $staff[] = [
            'id' => (int) $row['id'],
            'name' => $name,
            'aliases' => $aliases,
            'internal' => $internal,
            'role' => (string) ($row['role'] ?? ''),
        ];
    }

    $choices = [];
    $seenNames = [];
    foreach ($staff as $person) {
        $key = pcvc_wfsp_name_key($person['name']);
        if (isset($seenNames[$key])) {
            continue;
        }
        $seenNames[$key] = true;
        $label = $person['name'];
        if (!$person['internal'] && $person['role'] !== '') {
            $label .= ' (' . $person['role'] . ')';
        }
        $choices[] = [
            'value' => $person['name'],
            'label' => $label,
            'aliases' => $person['aliases'],
            'staff' => true,
        ];
    }

    usort($choices, static fn ($a, $b) => strcasecmp($a['label'], $b['label']));
    return $choices;
}

/**
 * Map a saved person-in-charge value to selected options.
 * Existing short names are matched to staff only when exactly one staff member matches.
 *
 * @return array{selected: list<string>, extra: list<array{value:string,label:string}>}
 */
function pcvc_wfsp_selected_people(string $saved, array $choices): array
{
    $selected = [];
    $extra = [];
    foreach (pcvc_wfsp_split_people($saved) as $token) {
        $key = pcvc_wfsp_name_key($token);
        $matches = [];
        foreach ($choices as $choice) {
            if (in_array($key, $choice['aliases'], true)) {
                $matches[$choice['value']] = $choice['value'];
            }
        }
        if (count($matches) === 1) {
            $value = array_values($matches)[0];
        } else {
            $value = $token;
            $extra[$key] = ['value' => $token, 'label' => $token];
        }
        if (!in_array($value, $selected, true)) {
            $selected[] = $value;
        }
    }
    return ['selected' => $selected, 'extra' => array_values($extra)];
}

function pcvc_wfsp_split_institutions(string $value): array
{
    $parts = preg_split('/\s*(?:\/|\n)\s*/u', $value) ?: [];
    $out = [];
    foreach ($parts as $part) {
        $part = trim(preg_replace('/\s+/u', ' ', (string) $part) ?? (string) $part);
        if ($part !== '') {
            $out[] = $part;
        }
    }
    return $out;
}

/** Colleges and universities recorded in the system. */
function pcvc_wfsp_institution_choices(mysqli $conn): array
{
    $names = [];
    $sources = [
        ['universities', 'name'],
        ['edu_mandate_institutions', 'name'],
    ];
    foreach ($sources as [$table, $column]) {
        $exists = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
        if (!$exists || $exists->num_rows === 0) {
            continue;
        }
        $res = $conn->query("SELECT `$column` AS name FROM `$table` WHERE `$column` IS NOT NULL AND `$column` <> ''");
        if (!$res) {
            continue;
        }
        while ($row = $res->fetch_assoc()) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $row['name']) ?? (string) $row['name']);
            if ($name === '') {
                continue;
            }
            $key = pcvc_wfsp_name_key($name);
            if (!isset($names[$key])) {
                $names[$key] = $name;
            }
        }
    }
    $choices = array_values($names);
    usort($choices, 'strcasecmp');
    return $choices;
}

/**
 * @return array{selected: list<string>, extra: list<string>}
 */
function pcvc_wfsp_selected_institutions(string $saved, array $choices): array
{
    $byKey = [];
    foreach ($choices as $choice) {
        $byKey[pcvc_wfsp_name_key($choice)] = $choice;
    }
    $selected = [];
    $extra = [];
    foreach (pcvc_wfsp_split_institutions($saved) as $token) {
        $key = pcvc_wfsp_name_key($token);
        if (isset($byKey[$key])) {
            $value = $byKey[$key];
        } else {
            $value = $token;
            $extra[$key] = $token;
        }
        if (!in_array($value, $selected, true)) {
            $selected[] = $value;
        }
    }
    return ['selected' => $selected, 'extra' => array_values($extra)];
}

function pcvc_wfsp_join_posted_list($value): string
{
    if (!is_array($value)) {
        return trim((string) $value);
    }
    $names = [];
    foreach ($value as $name) {
        if (is_array($name)) {
            continue;
        }
        $name = trim((string) $name);
        if ($name !== '' && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    return implode(' / ', $names);
}

/** Application portals and channels recorded in the system's platforms list. */
function pcvc_wfsp_portal_choices(mysqli $conn): array
{
    $exists = $conn->query("SHOW TABLES LIKE 'platforms'");
    if (!$exists || $exists->num_rows === 0) {
        return [];
    }
    $names = [];
    $res = $conn->query("SELECT platform_name FROM platforms WHERE platform_name IS NOT NULL AND platform_name <> '' ORDER BY platform_name");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $row['platform_name']) ?? (string) $row['platform_name']);
            if ($name === '') {
                continue;
            }
            $key = pcvc_wfsp_name_key($name);
            if (!isset($names[$key])) {
                $names[$key] = $name;
            }
        }
    }
    $choices = array_values($names);
    usort($choices, 'strcasecmp');
    return $choices;
}

function pcvc_wfsp_selected_portal(string $saved, array $choices): string
{
    $key = pcvc_wfsp_name_key($saved);
    if ($key === '') {
        return '';
    }
    foreach ($choices as $choice) {
        if (pcvc_wfsp_name_key($choice) === $key) {
            return $choice;
        }
    }
    return trim($saved);
}

/** Saved weekly plans, newest first, with the number of platforms in each. */
function pcvc_wfsp_saved_week_plans(mysqli $conn): array
{
    pcvc_wfsp_ensure_schema($conn);
    $plans = [];
    $res = $conn->query(
        "SELECT week_start,
                COUNT(*) AS platforms,
                SUM(CASE WHEN LOWER(TRIM(COALESCE(focused_this_week, ''))) LIKE 'yes%' THEN 1 ELSE 0 END) AS focused_yes,
                SUM(CASE WHEN LOWER(TRIM(COALESCE(focused_this_week, ''))) LIKE 'no%' THEN 1 ELSE 0 END) AS focused_no
         FROM weekly_focus_study_platforms
         WHERE week_start IS NOT NULL
         GROUP BY week_start
         ORDER BY week_start DESC"
    );
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $plans[] = [
                'week_start' => (string) $row['week_start'],
                'platforms' => (int) $row['platforms'],
                'focused_yes' => (int) $row['focused_yes'],
                'focused_no' => (int) $row['focused_no'],
            ];
        }
    }
    return $plans;
}

function pcvc_wfsp_normalize_posted_rows(array $posted): array
{
    $portals = $posted['portal_channel'] ?? [];
    $portalOriginals = $posted['portal_channel_original'] ?? [];
    $portalChanged = $posted['portal_channel_changed'] ?? [];
    $institutions = $posted['institutions'] ?? [];
    $institutionOriginals = $posted['institutions_original'] ?? [];
    $institutionChanged = $posted['institutions_changed'] ?? [];
    $people = $posted['person_in_charge'] ?? [];
    $originals = $posted['person_in_charge_original'] ?? [];
    $changed = $posted['person_in_charge_changed'] ?? [];
    $focus = $posted['focused_this_week'] ?? [];
    if (!is_array($portals)) {
        return [];
    }
    $rows = [];
    foreach (array_keys($portals) as $key) {
        $postedPortal = $portals[$key] ?? '';
        $hasPortalOriginal = is_array($portalOriginals) && array_key_exists($key, $portalOriginals);
        $portalWasChanged = is_array($portalChanged) && (string) ($portalChanged[$key] ?? '0') === '1';
        if ($hasPortalOriginal && !$portalWasChanged) {
            $portal = trim((string) $portalOriginals[$key]);
        } elseif (is_array($postedPortal)) {
            $portal = pcvc_wfsp_join_posted_list($postedPortal);
        } else {
            $portal = trim((string) $postedPortal);
        }
        $postedInst = is_array($institutions) ? ($institutions[$key] ?? '') : '';
        $hasInstOriginal = is_array($institutionOriginals) && array_key_exists($key, $institutionOriginals);
        $instWasChanged = is_array($institutionChanged) && (string) ($institutionChanged[$key] ?? '0') === '1';
        if ($hasInstOriginal && !$instWasChanged) {
            $inst = trim((string) $institutionOriginals[$key]);
        } else {
            $inst = pcvc_wfsp_join_posted_list($postedInst);
        }
        $postedPerson = is_array($people) ? ($people[$key] ?? '') : '';
        $hasOriginal = is_array($originals) && array_key_exists($key, $originals);
        $wasChanged = is_array($changed) && (string) ($changed[$key] ?? '0') === '1';
        if ($hasOriginal && !$wasChanged) {
            $person = trim((string) $originals[$key]);
        } elseif (is_array($postedPerson)) {
            $names = [];
            foreach ($postedPerson as $name) {
                if (is_array($name)) {
                    continue;
                }
                $name = trim((string) $name);
                if ($name !== '' && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
            $person = implode(' / ', $names);
        } else {
            $person = trim((string) $postedPerson);
        }
        $week = pcvc_wfsp_normalize_focus(trim((string) (is_array($focus) ? ($focus[$key] ?? '') : '')));
        if ($portal === '' && $inst === '' && $person === '' && $week === '') {
            continue;
        }
        $rows[] = [
            'portal_channel' => mb_substr($portal, 0, 255),
            'institutions' => mb_substr($inst, 0, 4000),
            'person_in_charge' => mb_substr($person, 0, 4000),
            'focused_this_week' => mb_substr($week, 0, 4000),
        ];
    }
    return $rows;
}

function pcvc_wfsp_rows_signature(array $rows): string
{
    $norm = [];
    foreach ($rows as $row) {
        $norm[] = [
            trim((string) ($row['portal_channel'] ?? '')),
            trim((string) ($row['institutions'] ?? '')),
            trim((string) ($row['person_in_charge'] ?? '')),
            trim((string) ($row['focused_this_week'] ?? '')),
        ];
    }
    return json_encode($norm, JSON_UNESCAPED_UNICODE) ?: '';
}

function pcvc_wfsp_change_summary(array $before, array $after): string
{
    $old = [];
    foreach ($before as $row) {
        $key = strtolower(trim((string) $row['portal_channel'])) . '|' . strtolower(trim((string) $row['institutions']));
        $old[$key] = $row;
    }
    $changes = [];
    $seen = [];
    foreach ($after as $i => $row) {
        $key = strtolower(trim((string) $row['portal_channel'])) . '|' . strtolower(trim((string) $row['institutions']));
        $seen[$key] = true;
        $label = trim((string) $row['portal_channel']);
        if ($label === '') {
            $label = 'Row ' . ($i + 1);
        }
        if (!isset($old[$key])) {
            $changes[] = $label . ': added (focus: ' . (trim((string) $row['focused_this_week']) ?: 'not set') . ')';
            continue;
        }
        $prev = $old[$key];
        $bits = [];
        if (trim((string) $prev['person_in_charge']) !== trim((string) $row['person_in_charge'])) {
            $bits[] = 'person in charge: ' . (trim((string) $row['person_in_charge']) ?: 'not set');
        }
        if (trim((string) $prev['focused_this_week']) !== trim((string) $row['focused_this_week'])) {
            $bits[] = 'focused this week: ' . (trim((string) $row['focused_this_week']) ?: 'not set');
        }
        if ($bits !== []) {
            $changes[] = $label . ': ' . implode('; ', $bits);
        }
    }
    foreach ($old as $key => $row) {
        if (!isset($seen[$key])) {
            $changes[] = trim((string) $row['portal_channel']) . ': removed';
        }
    }
    if ($changes === []) {
        return 'The weekly focus list was saved.';
    }
    return implode("\n", $changes);
}

function pcvc_wfsp_save_rows(mysqli $conn, array $rows, ?string $weekStart = null): void
{
    // There is always one weekly plan, stored on the current week and edited in place.
    $weekStart = pcvc_wfsp_week_start();
    $conn->begin_transaction();
    try {
        $conn->query('DELETE FROM weekly_focus_study_platforms');
        pcvc_wfsp_insert_rows($conn, $weekStart, pcvc_wfsp_sort_rows($rows));
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

function pcvc_wfsp_page_url(): string
{
    return 'https://mis.visaconsultantcanada.com/admin-dashboard.php';
}

function pcvc_wfsp_table_html(array $rows): string
{
    $rows = pcvc_wfsp_sort_rows($rows);
    $html = '<table style="border-collapse:collapse;width:100%;font-size:13px" cellpadding="6">'
        . '<thead><tr style="background:#14532d;color:#fff">'
        . '<th style="border:1px solid #d1d5db">No.</th>'
        . '<th style="border:1px solid #d1d5db">Application Portal / Channel</th>'
        . '<th style="border:1px solid #d1d5db">Institution(s)</th>'
        . '<th style="border:1px solid #d1d5db">Person In Charge</th>'
        . '<th style="border:1px solid #d1d5db">Focused this week (Yes/No)</th>'
        . '</tr></thead><tbody>';
    foreach ($rows as $i => $row) {
        $html .= '<tr>'
            . '<td style="border:1px solid #d1d5db">' . ($i + 1) . '</td>'
            . '<td style="border:1px solid #d1d5db">' . pcvc_wfsp_h((string) $row['portal_channel']) . '</td>'
            . '<td style="border:1px solid #d1d5db">' . pcvc_wfsp_h((string) $row['institutions']) . '</td>'
            . '<td style="border:1px solid #d1d5db">' . pcvc_wfsp_h((string) $row['person_in_charge']) . '</td>'
            . '<td style="border:1px solid #d1d5db">' . pcvc_wfsp_h((string) $row['focused_this_week']) . '</td>'
            . '</tr>';
    }
    return $html . '</tbody></table>';
}

function pcvc_wfsp_send_email(string $to, string $name, string $updatedBy, string $summary, array $rows): array
{
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['sent' => false, 'error' => 'No valid email'];
    }
    try {
        require_once __DIR__ . '/mailer.php';
        $mail = app_mailer();
        $mail->addAddress($to, $name);
        $mail->Subject = 'Weekly focus Study Application Platforms updated';
        $link = pcvc_wfsp_page_url();
        $mail->isHTML(true);
        $mail->Body = '<div style="font-family:Segoe UI,Arial,sans-serif;color:#1e293b;line-height:1.5">'
            . '<p>Hello ' . pcvc_wfsp_h($name) . ',</p>'
            . '<p><strong>Weekly focus Study Application Platforms</strong> was updated by ' . pcvc_wfsp_h($updatedBy) . '.</p>'
            . '<p style="white-space:pre-line">' . pcvc_wfsp_h($summary) . '</p>'
            . pcvc_wfsp_table_html($rows)
            . '<p style="margin-top:16px">Open the MIS sidebar: <strong>Weekly focus Study Application Platforms</strong>.<br>'
            . '<a href="' . pcvc_wfsp_h($link) . '">' . pcvc_wfsp_h($link) . '</a></p>'
            . '<p>Parrot Canada Visa Consultant</p></div>';
        $plainRows = [];
        foreach (pcvc_wfsp_sort_rows($rows) as $i => $row) {
            $plainRows[] = ($i + 1) . '. ' . $row['portal_channel']
                . ' | ' . $row['institutions']
                . ' | ' . $row['person_in_charge']
                . ' | ' . $row['focused_this_week'];
        }
        $mail->AltBody = "Hello {$name},\n\nWeekly focus Study Application Platforms was updated by {$updatedBy}.\n\n{$summary}\n\n"
            . implode("\n", $plainRows)
            . "\n\nOpen the MIS: {$link}\n";
        $mail->send();
        return ['sent' => true, 'error' => ''];
    } catch (Throwable $e) {
        error_log('[weekly_focus] email: ' . $e->getMessage());
        return ['sent' => false, 'error' => $e->getMessage()];
    }
}

function pcvc_wfsp_whatsapp_template_name(): string
{
    xander_load_env_file();
    $name = trim(xander_env_get('WHATSAPP_WEEKLY_FOCUS_TEMPLATE_NAME'));
    return $name !== '' ? $name : 'pcvc_weekly_focus_update';
}

/**
 * Create the weekly-focus WhatsApp template on the Meta business account if it is missing.
 *
 * @return array{ok:bool,status:string,error:string,name:string}
 */
function pcvc_wfsp_ensure_whatsapp_template(): array
{
    require_once __DIR__ . '/student_status_notify.php';
    xander_load_env_file();
    $name = pcvc_wfsp_whatsapp_template_name();
    $lang = trim(xander_env_get('WHATSAPP_WEEKLY_FOCUS_TEMPLATE_LANG')) ?: 'en';
    $out = ['ok' => false, 'status' => '', 'error' => '', 'name' => $name];

    $token = trim(xander_env_get('WHATSAPP_ACCESS_TOKEN'));
    if ($token === '') {
        $token = trim(xander_env_get('WHATSAPP_TOKEN'));
    }
    $waba = trim(xander_env_get('WHATSAPP_BUSINESS_ID'));
    if ($token === '' || $waba === '') {
        $out['error'] = 'WhatsApp business id or token is missing.';
        return $out;
    }
    $version = trim(xander_env_get('META_GRAPH_VERSION')) ?: 'v21.0';

    $lookup = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($waba)
        . '/message_templates?name=' . rawurlencode($name)
        . '&fields=name,status,language,category&limit=20';
    $existing = xander_whatsapp_graph_get($lookup, $token);
    if (($existing['http'] ?? 0) >= 200 && ($existing['http'] ?? 0) < 300) {
        $rows = is_array($existing['json']['data'] ?? null) ? $existing['json']['data'] : [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row['name'] ?? '') !== $name) {
                continue;
            }
            $out['status'] = strtoupper(trim((string) ($row['status'] ?? '')));
            $out['ok'] = true;
            $out['language'] = (string) ($row['language'] ?? $lang);
            return $out;
        }
    }

    $bodyText = "Hello {{1}}, the Weekly focus Study Application Platforms for the week of {{2}} has been updated by the superadmin.\n\n"
        . "Update: {{3}}\n\n"
        . "Open the MIS and go to Study Abroad, then Weekly focus Study Application Platforms: {{4}}\n\n"
        . 'Thank you.';

    $payload = [
        'name' => $name,
        'language' => $lang,
        'category' => 'UTILITY',
        'allow_category_change' => true,
        'components' => [[
            'type' => 'BODY',
            'text' => $bodyText,
            'example' => [
                'body_text' => [[
                    'Sonia',
                    '21 Dec 2026 - 27 Dec 2026',
                    'Windsor: focused this week: Yes',
                    'https://mis.visaconsultantcanada.com/admin-dashboard.php',
                ]],
            ],
        ]],
    ];

    $createUrl = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($waba) . '/message_templates';
    $res = xander_whatsapp_graph_post($createUrl, $token, $payload);
    $json = is_array($res['json'] ?? null) ? $res['json'] : [];
    if (($res['http'] ?? 0) >= 200 && ($res['http'] ?? 0) < 300) {
        $out['ok'] = true;
        $out['status'] = strtoupper((string) ($json['status'] ?? 'SUBMITTED'));
        $out['id'] = (string) ($json['id'] ?? '');
        return $out;
    }

    $errMsg = (string) (($json['error']['message'] ?? '') ?: ($res['body'] ?? ''));
    if (stripos($errMsg, 'already exists') !== false) {
        $out['ok'] = true;
        $out['status'] = 'EXISTS';
        return $out;
    }
    $out['error'] = $errMsg !== '' ? $errMsg : ('Template creation failed with HTTP ' . (int) ($res['http'] ?? 0));
    return $out;
}

function pcvc_wfsp_send_whatsapp(array $staff, string $summary, ?string $weekStart = null): array
{
    require_once __DIR__ . '/student_status_notify.php';
    require_once __DIR__ . '/attendance_whatsapp_notify.php';
    xander_load_env_file();

    $phoneRaw = pcvc_admin_resolve_whatsapp_phone($staff);
    if ($phoneRaw === '') {
        return ['sent' => false, 'error' => 'No WhatsApp phone'];
    }
    $token = trim(xander_env_get('WHATSAPP_ACCESS_TOKEN'));
    if ($token === '') {
        $token = trim(xander_env_get('WHATSAPP_TOKEN'));
    }
    $phoneId = trim(xander_env_get('WHATSAPP_PHONE_NUMBER_ID'));
    $version = trim(xander_env_get('META_GRAPH_VERSION')) ?: 'v21.0';
    $defaultCc = trim(xander_env_get('WHATSAPP_DEFAULT_COUNTRY_CODE')) ?: '250';
    $to = xander_format_phone_for_whatsapp_e164($phoneRaw, $defaultCc);
    if ($token === '' || $phoneId === '' || $to === null || $to === '') {
        return ['sent' => false, 'error' => 'WhatsApp is not configured or phone is invalid'];
    }

    $template = pcvc_wfsp_whatsapp_template_name();
    $lang = trim(xander_env_get('WHATSAPP_WEEKLY_FOCUS_TEMPLATE_LANG')) ?: 'en';
    $name = pcvc_wfsp_admin_name($staff);
    $weekLabel = pcvc_wfsp_week_label(pcvc_wfsp_valid_week($weekStart));
    $change = trim((string) preg_replace('/\s+/', ' ', preg_replace('/^Week of [^\n]*\n?/', '', $summary)));
    if ($change === '') {
        $change = 'The weekly focus list was updated.';
    }
    if (strlen($change) > 700) {
        $change = substr($change, 0, 697) . '...';
    }
    $link = pcvc_wfsp_page_url();
    $note = 'Weekly focus Study Application Platforms for the week of ' . $weekLabel . ' was updated. '
        . $change
        . ' Open the MIS sidebar: Weekly focus Study Application Platforms. '
        . $link;
    $url = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($phoneId) . '/messages';

    $templateStatus = pcvc_wfsp_ensure_whatsapp_template();
    $out = ['sent' => false, 'method' => '', 'error' => (string) ($templateStatus['error'] ?? '')];
    if (($templateStatus['status'] ?? '') === 'APPROVED') {
        $out = xander_whatsapp_send_template_or_session(
            (string) $to,
            $url,
            $token,
            $template,
            $lang,
            4,
            [$name, $weekLabel, $change, $link],
            "Hello {$name}, {$note}"
        );
    }

    // Until Meta approves the dedicated template, use the approved staff update template.
    if (empty($out['sent'])) {
        $fallback = xander_whatsapp_send_template_or_session(
            (string) $to,
            $url,
            $token,
            'pcvc_staff_update',
            'en',
            2,
            [$name, $note],
            "Hello {$name}, {$note}"
        );
        if (!empty($fallback['sent'])) {
            $fallback['method'] = 'template_fallback_pcvc_staff_update';
        } elseif (!empty($out['error'])) {
            $fallback['error'] = trim((string) ($fallback['error'] ?? '') . ' | ' . (string) $out['error'], ' |');
        }
        $out = $fallback;
    }

    return [
        'sent' => !empty($out['sent']),
        'error' => (string) ($out['error'] ?? ''),
        'method' => (string) ($out['method'] ?? ''),
    ];
}

function pcvc_wfsp_notify_staff(mysqli $conn, int $byAdminId, string $byName, string $summary, array $rows, ?string $weekStart = null): array
{
    $weekStart = pcvc_wfsp_valid_week($weekStart);
    $summary = 'Week of ' . pcvc_wfsp_week_label($weekStart) . "\n" . $summary;
    @set_time_limit(300);
    $result = ['email_sent' => 0, 'email_failed' => 0, 'whatsapp_sent' => 0, 'whatsapp_failed' => 0, 'recipients' => 0];
    foreach (pcvc_wfsp_notification_recipients($conn, $byAdminId) as $staff) {
        $result['recipients']++;
        $name = pcvc_wfsp_admin_name($staff);
        if ($staff['notify_email']) {
            $email = pcvc_wfsp_send_email(trim((string) ($staff['email'] ?? '')), $name, $byName, $summary, $rows);
            $result[!empty($email['sent']) ? 'email_sent' : 'email_failed']++;
        }
        if ($staff['notify_whatsapp']) {
            $wa = pcvc_wfsp_send_whatsapp($staff, $summary, $weekStart);
            $result[!empty($wa['sent']) ? 'whatsapp_sent' : 'whatsapp_failed']++;
        }
    }

    $stmt = $conn->prepare(
        'INSERT INTO weekly_focus_study_platform_updates
            (updated_by_admin_id, updated_by_name, week_start, change_summary, email_sent, email_failed, whatsapp_sent, whatsapp_failed)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt) {
        $stmt->bind_param(
            'isssiiii',
            $byAdminId,
            $byName,
            $weekStart,
            $summary,
            $result['email_sent'],
            $result['email_failed'],
            $result['whatsapp_sent'],
            $result['whatsapp_failed']
        );
        $stmt->execute();
        $stmt->close();
    }
    return $result;
}
