<?php
declare(strict_types=1);

const PCVC_CHECKOUT_MIN_JOBS_TODAY   = 10;
const PCVC_YVETTE_DAILY_JOB_TARGET   = 5;
const PCVC_CHECKOUT_FULL_DAY_HOURS   = 7;
const PCVC_CHECKOUT_FULL_DAY_MINUTES = 480;

/**
 * Daily finished-job target. Username yvette26 is 5. Everyone else is 10.
 *
 * @param list<int> $adminIds
 * @return array<int, int>
 */
function pcvc_daily_job_targets_for_admins(mysqli $conn, array $adminIds): array
{
    $targets = [];
    foreach ($adminIds as $adminId) {
        $id = (int) $adminId;
        if ($id > 0) {
            $targets[$id] = PCVC_CHECKOUT_MIN_JOBS_TODAY;
        }
    }
    if ($targets === []) {
        return $targets;
    }

    $idSql = implode(',', array_map('intval', array_keys($targets)));
    $res = $conn->query("SELECT id, username FROM admins WHERE id IN ({$idSql})");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $username = strtolower(trim((string) ($row['username'] ?? '')));
            if ($username === 'yvette26') {
                $targets[(int) $row['id']] = PCVC_YVETTE_DAILY_JOB_TARGET;
            }
        }
        $res->free();
    }

    return $targets;
}

function pcvc_daily_job_target(mysqli $conn, int $adminId): int
{
    $targets = pcvc_daily_job_targets_for_admins($conn, [$adminId]);

    return $targets[$adminId] ?? PCVC_CHECKOUT_MIN_JOBS_TODAY;
}

/**
 * Ensure job_list.completed_at exists (when a job was marked completed).
 */
function pcvc_ensure_job_list_completed_at(mysqli $conn): void
{
    $cols = $conn->query("SHOW COLUMNS FROM job_list LIKE 'completed_at'");
    if ($cols && $cols->num_rows === 0) {
        @$conn->query(
            'ALTER TABLE job_list ADD COLUMN completed_at DATETIME NULL DEFAULT NULL AFTER status'
        );
    }
    if ($cols) {
        $cols->free();
    }
}

/**
 * Best-effort completion timestamp when legacy rows lack completed_at.
 */
function pcvc_infer_job_completed_at(int $jobId, string $createdAt, string $screenshotPath): string
{
    $path = trim($screenshotPath);
    if ($path !== '' && preg_match('/job_' . $jobId . '_(\d{10,})_/', $path, $m)) {
        $ts = (int) $m[1];
        if ($ts > 0) {
            return gmdate('Y-m-d H:i:s', $ts);
        }
    }

    $created = trim($createdAt);
    if ($created !== '') {
        return $created;
    }

    return gmdate('Y-m-d H:i:s');
}

/**
 * Backfill completed_at for jobs marked completed before the column existed.
 */
function pcvc_backfill_job_list_completed_at(mysqli $conn): void
{
    pcvc_ensure_job_list_completed_at($conn);

    $res = $conn->query("
        SELECT id, created_at, screenshot_path
        FROM job_list
        WHERE status = 'completed' AND completed_at IS NULL
        ORDER BY id DESC
        LIMIT 1000
    ");
    if (!$res) {
        return;
    }

    $upd = $conn->prepare('UPDATE job_list SET completed_at = ? WHERE id = ? AND completed_at IS NULL');
    if (!$upd) {
        $res->free();

        return;
    }

    while ($row = $res->fetch_assoc()) {
        $jobId = (int) ($row['id'] ?? 0);
        if ($jobId <= 0) {
            continue;
        }
        $completedAt = pcvc_infer_job_completed_at(
            $jobId,
            (string) ($row['created_at'] ?? ''),
            (string) ($row['screenshot_path'] ?? '')
        );
        $upd->bind_param('si', $completedAt, $jobId);
        $upd->execute();
    }

    $upd->close();
    $res->free();
}

/**
 * Mark a job completed and always stamp completed_at.
 */
function pcvc_job_list_mark_completed(mysqli $conn, int $jobId, ?string $completedAt = null): void
{
    pcvc_ensure_job_list_completed_at($conn);
    $stamp = $completedAt ?: gmdate('Y-m-d H:i:s');
    $stmt = $conn->prepare("UPDATE job_list SET status = 'completed', completed_at = ? WHERE id = ?");
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('si', $stamp, $jobId);
    $stmt->execute();
    $stmt->close();
}

/** Count task completions for the UTC work date used by the task submission forms. */
function pcvc_count_jobs_completed_on_date(mysqli $conn, int $admin_id, string $date): int
{
    pcvc_ensure_job_list_completed_at($conn);
    $start = new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC'));
    $end = $start->modify('+1 day')->format('Y-m-d H:i:s');
    $count = (int) $conn->execute_query(
        "SELECT COUNT(*) FROM job_list
         WHERE admin_id = ? AND status = 'completed' AND completed_at >= ? AND completed_at < ?",
        [$admin_id, $start->format('Y-m-d H:i:s'), $end]
    )->fetch_column();

    $legacy = $conn->execute_query(
        "SELECT id, created_at, screenshot_path FROM job_list
         WHERE admin_id = ? AND status = 'completed' AND completed_at IS NULL",
        [$admin_id]
    );
    while ($job = $legacy->fetch_assoc()) {
        $stamp = pcvc_infer_job_completed_at((int) $job['id'], (string) $job['created_at'], (string) $job['screenshot_path']);
        if (substr($stamp, 0, 10) === $date) {
            $count++;
        }
    }

    return $count;
}

function pcvc_attendance_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function pcvc_attendance_legacy_timezone(mixed $value): DateTimeZone
{
    return new DateTimeZone(is_string($value) && in_array($value, timezone_identifiers_list(), true) ? $value : 'UTC');
}

/** Resolve the active work date, including check-ins saved in a device timezone before the UTC change. */
function pcvc_attendance_current_entry(mysqli $conn, int $adminId, DateTimeImmutable $now, DateTimeZone $legacyTimezone): ?array
{
    $utc = new DateTimeZone('UTC');
    $utcDate = $now->setTimezone($utc)->format('Y-m-d');
    $legacyDate = $now->setTimezone($legacyTimezone)->format('Y-m-d');
    $rows = $conn->execute_query(
        'SELECT id, date, check_in_time, check_in_timezone, check_out_time FROM attendance
         WHERE admin_id = ? AND date IN (?, ?) AND check_in_time IS NOT NULL
         ORDER BY (check_in_timezone IS NOT NULL) DESC, check_in_time DESC, id DESC',
        [$adminId, $utcDate, $legacyDate]
    );
    $legacyEntry = null;
    while ($row = $rows->fetch_assoc()) {
        $storedTimezone = $row['check_in_timezone'] === null ? $legacyTimezone : pcvc_attendance_legacy_timezone($row['check_in_timezone']);
        $started = new DateTimeImmutable($row['check_in_time'], $storedTimezone);
        $row['started_at'] = $started;
        $row['work_date'] = $started->setTimezone($utc)->format('Y-m-d');
        if ($row['work_date'] === $utcDate) {
            return $row;
        }
        // Finish a legacy same-day shift even when its local midnight differs from UTC.
        if ($row['check_in_timezone'] === null && $row['date'] === $legacyDate && $started <= $now) {
            $legacyEntry ??= $row;
        }
    }

    return $legacyEntry;
}

function pcvc_attendance_record_checkin(
    mysqli $conn,
    int $adminId,
    DateTimeImmutable $now,
    DateTimeZone $legacyTimezone,
    string $location,
    float $lat,
    float $lng
): bool {
    $lock = 'pcvc-attendance-checkin:' . $adminId;
    if ((int) $conn->execute_query('SELECT GET_LOCK(?, 3)', [$lock])->fetch_column() !== 1) {
        throw new RuntimeException('Could not lock attendance check-in.');
    }
    try {
        if (pcvc_attendance_current_entry($conn, $adminId, $now, $legacyTimezone) !== null) {
            return false;
        }
        $utc = $now->setTimezone(new DateTimeZone('UTC'));
        $conn->execute_query(
            "INSERT INTO attendance (admin_id, date, check_in_time, check_in_timezone, check_in_location, check_in_lat, check_in_lng)
             VALUES (?, ?, ?, 'UTC', ?, ?, ?)",
            [$adminId, $utc->format('Y-m-d'), $utc->format('Y-m-d H:i:s'), $location, $lat, $lng]
        );
        return true;
    } finally {
        $conn->execute_query('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** The daily target and worked-time rules used for checkout and its on-screen preview. */
function pcvc_validate_attendance_checkout(mysqli $conn, int $adminId, array $entry, DateTimeImmutable $now): array
{
    $jobsCompleted = pcvc_count_jobs_completed_on_date($conn, $adminId, $entry['work_date']);
    $jobsRequired = pcvc_daily_job_target($conn, $adminId);
    $elapsed = max(0, (int) ceil(($now->getTimestamp() - $entry['started_at']->getTimestamp()) / 60));
    $eligible = $jobsCompleted >= $jobsRequired;
    $message = '';

    if (!$eligible) {
        $message = sprintf(
            'Complete at least %d jobs before checking out. You have completed %d of %d.',
            $jobsRequired,
            $jobsCompleted,
            $jobsRequired
        );
    } elseif ($elapsed >= PCVC_CHECKOUT_FULL_DAY_HOURS * 60) {
        $message = sprintf(
            '%d+ hours worked. Salary will be calculated for %d hours.',
            PCVC_CHECKOUT_FULL_DAY_HOURS,
            (int) (PCVC_CHECKOUT_FULL_DAY_MINUTES / 60)
        );
    }

    return [
        'ok' => $eligible,
        'message' => $message,
        'jobs_completed' => $jobsCompleted,
        'jobs_required' => $jobsRequired,
        'elapsed_minutes' => $elapsed,
        'salary_eligible' => $eligible,
    ];
}

function pcvc_attendance_checkout_status(mysqli $conn, int $adminId, DateTimeImmutable $now, DateTimeZone $legacyTimezone): array
{
    $entry = pcvc_attendance_current_entry($conn, $adminId, $now, $legacyTimezone);
    $workDate = $entry['work_date'] ?? $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
    $validation = $entry === null ? [
        'ok' => false,
        'message' => 'You must check in first.',
        'jobs_completed' => pcvc_count_jobs_completed_on_date($conn, $adminId, $workDate),
        'jobs_required' => pcvc_daily_job_target($conn, $adminId),
        'elapsed_minutes' => 0,
        'salary_eligible' => false,
    ] : pcvc_validate_attendance_checkout($conn, $adminId, $entry, $now);

    return [
        'checked_in' => $entry !== null,
        'check_in_time' => $entry['check_in_time'] ?? null,
        'check_out_time' => $entry['check_out_time'] ?? null,
        'work_date' => $workDate,
        'jobs_completed' => $validation['jobs_completed'],
        'jobs_required' => $validation['jobs_required'],
        'elapsed_minutes' => $validation['elapsed_minutes'],
        'full_day_hours' => PCVC_CHECKOUT_FULL_DAY_HOURS,
        'can_checkout' => $validation['ok'],
        'block_reason' => $validation['message'],
        'salary_eligible' => $validation['salary_eligible'],
    ];
}

/**
 * Billable minutes: < 7h actual time, >= 7h counts as 8h (480 min).
 */
function pcvc_attendance_billable_minutes(int $elapsed_minutes): int
{
    $threshold = PCVC_CHECKOUT_FULL_DAY_HOURS * 60;

    if ($elapsed_minutes >= $threshold) {
        return PCVC_CHECKOUT_FULL_DAY_MINUTES;
    }

    return max(0, $elapsed_minutes);
}

/**
 * Compute daily salary at checkout (weekend = 0, >= 7h → 8h pay, else actual time).
 *
 * @return array{
 *   minutes: int,
 *   salary: int,
 *   break_minutes: int,
 *   is_weekend: bool,
 *   salary_per_minute: float,
 *   work_label: string,
 *   salary_label: string
 * }
 */
function pcvc_attendance_compute_checkout_salary(
    mysqli $conn,
    int $admin_id,
    int $elapsed_minutes,
    string $date,
    bool $salary_eligible = true
): array {
    require_once __DIR__ . '/daily_attendance_notify.php';

    $dayOfWeek = (int) date('w', strtotime($date . ' 12:00:00'));
    $isWeekend = ($dayOfWeek === 0 || $dayOfWeek === 6);

    $actualMinutes = max(0, $elapsed_minutes);

    if ($isWeekend || !$salary_eligible) {
        return [
            'minutes'           => 0,
            'salary'            => 0,
            'break_minutes'     => 0,
            'is_weekend'        => $isWeekend,
            'salary_per_minute' => 0.0,
            'work_label'        => pcvc_daily_attendance_format_duration($actualMinutes),
            'salary_label'      => pcvc_daily_attendance_format_salary(0),
        ];
    }

    $salaryPerMinute = 8.33;
    $allowedBreak = 0;
    $stmt = $conn->prepare('SELECT salary_per_minute, allowed_break_minutes FROM admins WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $admin_id);
        $stmt->execute();
        $stmt->bind_result($dbRate, $dbBreak);
        if ($stmt->fetch()) {
            $salaryPerMinute = (float) ($dbRate ?: 8.33);
            $allowedBreak = (int) ($dbBreak ?? 0);
        }
        $stmt->close();
    }

    $effectiveMinutes = pcvc_attendance_billable_minutes($elapsed_minutes);
    $salary = (int) round($effectiveMinutes * $salaryPerMinute);

    return [
        'minutes'           => $effectiveMinutes,
        'salary'            => $salary,
        'break_minutes'     => $allowedBreak,
        'is_weekend'        => false,
        'salary_per_minute' => $salaryPerMinute,
        'work_label'        => pcvc_daily_attendance_format_duration($effectiveMinutes),
        'salary_label'      => pcvc_daily_attendance_format_salary($salary),
    ];
}

/**
 * Persist checkout times/salary and return payload for API + notifications.
 *
 * @return array<string, mixed>|null
 */
function pcvc_attendance_save_checkout(
    mysqli $conn,
    int $admin_id,
    int $attendance_id,
    string $check_in_time,
    string $now,
    string $today,
    string $location,
    float $lat,
    float $lng,
    int $elapsed_minutes,
    bool $salary_eligible = true
): ?array {
    $pay = pcvc_attendance_compute_checkout_salary(
        $conn,
        $admin_id,
        $elapsed_minutes,
        $today,
        $salary_eligible
    );

    $stmt = $conn->prepare("
        UPDATE attendance SET
            check_out_time = ?,
            check_out_location = ?,
            check_out_lat = ?,
            check_out_lng = ?,
            break_duration_minutes = ?,
            total_work_minutes = ?,
            total_payment_rwf = ?,
            daily_salary_rwf = ?
        WHERE id = ?
    ");
    if (!$stmt) {
        return null;
    }

    $minutes = $pay['minutes'];
    $salary = $pay['salary'];
    $break = $pay['break_minutes'];

    $stmt->bind_param(
        'ssddiiiii',
        $now,
        $location,
        $lat,
        $lng,
        $break,
        $minutes,
        $salary,
        $salary,
        $attendance_id
    );
    $ok = $stmt->execute();
    $stmt->close();

    if (!$ok) {
        return null;
    }

    return [
        'attendance_id'     => $attendance_id,
        'check_in_time'     => $check_in_time,
        'check_out_time'    => $now,
        'date'              => $today,
        'worked_minutes'    => $minutes,
        'daily_salary_rwf'  => $salary,
        'work_label'        => $pay['work_label'],
        'salary_label'      => $pay['salary_label'],
        'is_weekend'        => $pay['is_weekend'],
        'salary_per_minute' => $pay['salary_per_minute'],
    ];
}
