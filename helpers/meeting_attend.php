<?php
declare(strict_types=1);

/**
 * Meeting Attend Management — scheduled staff meetings with continuous email + WhatsApp reminders (Kigali time).
 */

require_once __DIR__ . '/env_load.php';
require_once __DIR__ . '/mail_smtp.php';
require_once __DIR__ . '/student_status_notify.php';

const MEETING_ATTEND_TZ = 'Africa/Kigali';

function meeting_attend_ensure_schema(mysqli $conn): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $conn->query(
        "CREATE TABLE IF NOT EXISTS meeting_attend_meetings (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(220) NOT NULL,
            meeting_at DATETIME NOT NULL,
            timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Kigali',
            join_url VARCHAR(500) NOT NULL DEFAULT '',
            notes TEXT NULL,
            remind_every_minutes INT UNSIGNED NOT NULL DEFAULT 120,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_by INT UNSIGNED NULL,
            last_reminder_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_meeting_attend_active_at (active, meeting_at),
            KEY idx_meeting_attend_last (last_reminder_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $conn->query(
        "CREATE TABLE IF NOT EXISTS meeting_attend_attendees (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            meeting_id INT UNSIGNED NOT NULL,
            admin_id INT UNSIGNED NOT NULL,
            display_name VARCHAR(190) NOT NULL DEFAULT '',
            email VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(60) NOT NULL DEFAULT '',
            remind_email TINYINT(1) NOT NULL DEFAULT 1,
            remind_whatsapp TINYINT(1) NOT NULL DEFAULT 1,
            last_email_at DATETIME NULL,
            last_whatsapp_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_meeting_attend_person (meeting_id, admin_id),
            KEY idx_meeting_attend_meeting (meeting_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $conn->query(
        "CREATE TABLE IF NOT EXISTS meeting_attend_reminder_log (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            meeting_id INT UNSIGNED NOT NULL,
            attendee_id INT UNSIGNED NOT NULL,
            channel VARCHAR(20) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'sent',
            detail VARCHAR(500) NOT NULL DEFAULT '',
            sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_meeting_attend_log_meeting (meeting_id, sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    // JSON map of reminder slot keys already delivered (smart schedule).
    $col = @$conn->query("SHOW COLUMNS FROM meeting_attend_meetings LIKE 'reminder_slots_sent'");
    if ($col && $col->num_rows === 0) {
        @$conn->query('ALTER TABLE meeting_attend_meetings ADD COLUMN reminder_slots_sent JSON NULL AFTER last_reminder_at');
    }
    if ($col instanceof mysqli_result) {
        $col->free();
    }
}

function meeting_attend_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function meeting_attend_company_name(): string
{
    return defined('PCVC_COMPANY_DISPLAY_NAME') ? (string) PCVC_COMPANY_DISPLAY_NAME : 'Parrot Canada';
}

/**
 * @return list<array<string,mixed>>
 */
function meeting_attend_staff_roster(mysqli $conn): array
{
    $cols = [];
    $chk = @$conn->query('SHOW COLUMNS FROM admins');
    if ($chk) {
        while ($c = $chk->fetch_assoc()) {
            $cols[strtolower((string) ($c['Field'] ?? ''))] = true;
        }
        $chk->free();
    }
    $hasStatus = isset($cols['account_status']);
    $phoneExpr = isset($cols['phone_number'])
        ? 'phone_number'
        : (isset($cols['phone']) ? 'phone' : "''");
    $nameParts = [];
    if (isset($cols['full_name'])) {
        $nameParts[] = "NULLIF(TRIM(full_name), '')";
    }
    if (isset($cols['first_name']) || isset($cols['last_name'])) {
        $nameParts[] = "NULLIF(TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))), '')";
    }
    if (isset($cols['username'])) {
        $nameParts[] = "NULLIF(TRIM(username), '')";
    }
    $nameParts[] = "CONCAT('Staff #', id)";
    $displayExpr = 'COALESCE(' . implode(', ', $nameParts) . ')';

    $sql = "SELECT id, email, role, username, {$phoneExpr} AS phone_number, {$displayExpr} AS display_name
            FROM admins
            WHERE id > 0";
    if ($hasStatus) {
        $sql .= " AND LOWER(TRIM(COALESCE(account_status,'active'))) <> 'pending'";
    }
    $sql .= ' ORDER BY display_name ASC, id ASC';
    $res = $conn->query($sql);
    $rows = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $name = trim((string) ($row['display_name'] ?? ''));
            if ($name === '') {
                $name = 'Staff #' . (int) $row['id'];
            }
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $name,
                'email' => strtolower(trim((string) ($row['email'] ?? ''))),
                'phone' => trim((string) ($row['phone_number'] ?? '')),
                'role' => (string) ($row['role'] ?? ''),
            ];
        }
    }

    return $rows;
}

/**
 * @return array<string,mixed>|null
 */
function meeting_attend_get(mysqli $conn, int $id): ?array
{
    $st = $conn->prepare('SELECT * FROM meeting_attend_meetings WHERE id = ? LIMIT 1');
    if (!$st) {
        return null;
    }
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return is_array($row) ? $row : null;
}

/**
 * @return list<array<string,mixed>>
 */
function meeting_attend_attendees(mysqli $conn, int $meetingId): array
{
    $st = $conn->prepare(
        'SELECT * FROM meeting_attend_attendees WHERE meeting_id = ? ORDER BY display_name ASC, id ASC'
    );
    if (!$st) {
        return [];
    }
    $st->bind_param('i', $meetingId);
    $st->execute();
    $res = $st->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    $st->close();

    return $rows;
}

/**
 * @return list<array<string,mixed>>
 */
function meeting_attend_list(mysqli $conn, bool $activeOnly = false): array
{
    $sql = 'SELECT m.*,
            (SELECT COUNT(*) FROM meeting_attend_attendees a WHERE a.meeting_id = m.id) AS attendee_count
            FROM meeting_attend_meetings m';
    if ($activeOnly) {
        $sql .= ' WHERE m.active = 1';
    }
    $sql .= ' ORDER BY m.meeting_at DESC, m.id DESC LIMIT 100';
    $res = $conn->query($sql);
    $rows = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    return $rows;
}

function meeting_attend_format_kigali(string $meetingAt): string
{
    try {
        $dt = new DateTime($meetingAt, new DateTimeZone(MEETING_ATTEND_TZ));
    } catch (Throwable $e) {
        return $meetingAt;
    }

    return $dt->format('D, j M Y · H:i') . ' (Kigali)';
}

/**
 * @param list<int> $adminIds
 * @return array{ok:bool,id:int,error:string}
 */
function meeting_attend_save(
    mysqli $conn,
    array $input,
    array $adminIds,
    int $actorId,
    int $id = 0
): array {
    meeting_attend_ensure_schema($conn);
    $title = trim((string) ($input['title'] ?? ''));
    $joinUrl = trim((string) ($input['join_url'] ?? ''));
    $notes = trim((string) ($input['notes'] ?? ''));
    $meetingLocal = trim((string) ($input['meeting_at'] ?? ''));
    $every = max(15, min(24 * 60, (int) ($input['remind_every_minutes'] ?? 120)));
    $active = ((string) ($input['active'] ?? '1') === '1') ? 1 : 0;

    if ($title === '') {
        return ['ok' => false, 'id' => 0, 'error' => 'Enter the meeting name.'];
    }
    if ($joinUrl === '' || !filter_var($joinUrl, FILTER_VALIDATE_URL)) {
        return ['ok' => false, 'id' => 0, 'error' => 'Enter a valid joining link (https://…).'];
    }
    // datetime-local value → Kigali wall clock
    $meetingLocal = str_replace('T', ' ', $meetingLocal);
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $meetingLocal)) {
        return ['ok' => false, 'id' => 0, 'error' => 'Choose the meeting date and time in Kigali time.'];
    }
    if (strlen($meetingLocal) === 16) {
        $meetingLocal .= ':00';
    }
    try {
        $dt = new DateTime($meetingLocal, new DateTimeZone(MEETING_ATTEND_TZ));
    } catch (Throwable $e) {
        return ['ok' => false, 'id' => 0, 'error' => 'Invalid meeting time.'];
    }
    $meetingAt = $dt->format('Y-m-d H:i:s');
    $tz = MEETING_ATTEND_TZ;

    $ids = [];
    foreach ($adminIds as $raw) {
        $aid = (int) $raw;
        if ($aid > 0 && !in_array($aid, $ids, true)) {
            $ids[] = $aid;
        }
    }
    if ($ids === []) {
        return ['ok' => false, 'id' => 0, 'error' => 'Pick at least one staff member who should attend.'];
    }

    $roster = [];
    foreach (meeting_attend_staff_roster($conn) as $person) {
        $roster[(int) $person['id']] = $person;
    }

    if ($id > 0) {
        $st = $conn->prepare(
            'UPDATE meeting_attend_meetings
             SET title=?, meeting_at=?, timezone=?, join_url=?, notes=?, remind_every_minutes=?, active=?
             WHERE id=? LIMIT 1'
        );
        if (!$st) {
            return ['ok' => false, 'id' => 0, 'error' => 'Could not update the meeting.'];
        }
        $st->bind_param('sssssiii', $title, $meetingAt, $tz, $joinUrl, $notes, $every, $active, $id);
        if (!$st->execute()) {
            $st->close();
            return ['ok' => false, 'id' => 0, 'error' => 'Could not update the meeting.'];
        }
        $st->close();
        $meetingId = $id;
        $conn->query('DELETE FROM meeting_attend_attendees WHERE meeting_id = ' . (int) $meetingId);
    } else {
        $st = $conn->prepare(
            'INSERT INTO meeting_attend_meetings
             (title, meeting_at, timezone, join_url, notes, remind_every_minutes, active, created_by)
             VALUES (?, ?, ?, ?, ?, ?, 1, ?)'
        );
        if (!$st) {
            return ['ok' => false, 'id' => 0, 'error' => 'Could not create the meeting.'];
        }
        $st->bind_param('sssssii', $title, $meetingAt, $tz, $joinUrl, $notes, $every, $actorId);
        if (!$st->execute()) {
            $st->close();
            return ['ok' => false, 'id' => 0, 'error' => 'Could not create the meeting.'];
        }
        $meetingId = (int) $st->insert_id;
        $st->close();
    }

    $ins = $conn->prepare(
        'INSERT INTO meeting_attend_attendees
         (meeting_id, admin_id, display_name, email, phone, remind_email, remind_whatsapp)
         VALUES (?, ?, ?, ?, ?, 1, 1)'
    );
    if ($ins) {
        foreach ($ids as $aid) {
            $person = $roster[$aid] ?? null;
            if (!$person) {
                continue;
            }
            $name = (string) $person['name'];
            $email = (string) $person['email'];
            $phone = (string) $person['phone'];
            $ins->bind_param('iisss', $meetingId, $aid, $name, $email, $phone);
            $ins->execute();
        }
        $ins->close();
    }

    return ['ok' => true, 'id' => $meetingId, 'error' => ''];
}

function meeting_attend_delete(mysqli $conn, int $id): bool
{
    $id = max(0, $id);
    if ($id < 1) {
        return false;
    }
    $conn->query('DELETE FROM meeting_attend_reminder_log WHERE meeting_id = ' . $id);
    $conn->query('DELETE FROM meeting_attend_attendees WHERE meeting_id = ' . $id);
    $st = $conn->prepare('DELETE FROM meeting_attend_meetings WHERE id = ? LIMIT 1');
    if (!$st) {
        return false;
    }
    $st->bind_param('i', $id);
    $ok = $st->execute();
    $st->close();

    return (bool) $ok;
}

/**
 * Smart reminder slots (Kigali):
 * - Twice a day (09:00 & 17:00) on the two calendar days before the meeting
 * - 1 hour before start
 * - 10 minutes before start
 *
 * @return list<array{key:string,label:string,at:DateTime,window_minutes:int}>
 */
function meeting_attend_build_slots(DateTime $meetingDt): array
{
    $tz = $meetingDt->getTimezone();
    $slots = [];

    $meetingDay = (clone $meetingDt)->setTime(0, 0, 0);
    for ($dayOffset = 2; $dayOffset >= 1; $dayOffset--) {
        $day = (clone $meetingDay)->modify('-' . $dayOffset . ' days');
        foreach ([9 => 'morning', 17 => 'evening'] as $hour => $part) {
            $at = (clone $day)->setTime($hour, 0, 0);
            if ($at >= $meetingDt) {
                continue;
            }
            $slots[] = [
                'key' => sprintf('day_%s_%s', $at->format('Ymd'), $part),
                'label' => $dayOffset === 2
                    ? ($hour === 9 ? '2 days before · morning' : '2 days before · evening')
                    : ($hour === 9 ? '1 day before · morning' : '1 day before · evening'),
                'at' => $at,
                'window_minutes' => 90,
            ];
        }
    }

    $hourBefore = (clone $meetingDt)->modify('-60 minutes');
    $slots[] = [
        'key' => 'h1_' . $meetingDt->format('YmdHi'),
        'label' => '1 hour before',
        'at' => $hourBefore,
        'window_minutes' => 20,
    ];

    $tenBefore = (clone $meetingDt)->modify('-10 minutes');
    $slots[] = [
        'key' => 'm10_' . $meetingDt->format('YmdHi'),
        'label' => '10 minutes before',
        'at' => $tenBefore,
        'window_minutes' => 8,
    ];

    usort($slots, static fn ($a, $b) => $a['at'] <=> $b['at']);

    return $slots;
}

/**
 * @return array<string,bool>
 */
function meeting_attend_slots_sent_map(array $meeting): array
{
    $raw = $meeting['reminder_slots_sent'] ?? null;
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $out = [];
            foreach ($decoded as $k => $v) {
                if ($v) {
                    $out[(string) $k] = true;
                }
            }

            return $out;
        }
    }
    if (is_array($raw)) {
        $out = [];
        foreach ($raw as $k => $v) {
            if ($v) {
                $out[(string) $k] = true;
            }
        }

        return $out;
    }

    return [];
}

function meeting_attend_mark_slot_sent(mysqli $conn, int $meetingId, string $slotKey, array $existing): void
{
    $existing[$slotKey] = true;
    $json = json_encode($existing, JSON_UNESCAPED_UNICODE);
    $st = $conn->prepare(
        'UPDATE meeting_attend_meetings
         SET reminder_slots_sent = ?, last_reminder_at = UTC_TIMESTAMP()
         WHERE id = ? LIMIT 1'
    );
    if ($st) {
        $st->bind_param('si', $json, $meetingId);
        $st->execute();
        $st->close();
    }
}

/**
 * Next upcoming unsent slot for display (or null).
 *
 * @return array{key:string,label:string,at:DateTime}|null
 */
function meeting_attend_next_slot(array $meeting): ?array
{
    try {
        $meetingDt = new DateTime(
            (string) $meeting['meeting_at'],
            new DateTimeZone((string) ($meeting['timezone'] ?? MEETING_ATTEND_TZ))
        );
    } catch (Throwable $e) {
        return null;
    }
    $now = new DateTime('now', $meetingDt->getTimezone());
    $sent = meeting_attend_slots_sent_map($meeting);
    foreach (meeting_attend_build_slots($meetingDt) as $slot) {
        if (!empty($sent[$slot['key']])) {
            continue;
        }
        if ($slot['at'] > $now) {
            return $slot;
        }
        // Still show overdue unsent slots as "due now"
        $windowEnd = (clone $slot['at'])->modify('+' . (int) $slot['window_minutes'] . ' minutes');
        if ($now <= $windowEnd) {
            return $slot;
        }
    }

    return null;
}

function meeting_attend_message_body(array $meeting, string $attendeeName, string $slotLabel = ''): string
{
    $company = meeting_attend_company_name();
    $when = meeting_attend_format_kigali((string) ($meeting['meeting_at'] ?? ''));
    $title = (string) ($meeting['title'] ?? 'Meeting');
    $url = (string) ($meeting['join_url'] ?? '');
    $notes = trim((string) ($meeting['notes'] ?? ''));
    $lines = [
        'Hello ' . ($attendeeName !== '' ? $attendeeName : 'team') . ',',
        '',
        'Meeting reminder from ' . $company . ':',
        '• ' . $title,
        '• When: ' . $when,
        '• Join: ' . $url,
    ];
    if ($slotLabel !== '') {
        $lines[] = '• Reminder: ' . $slotLabel;
    }
    if ($notes !== '') {
        $lines[] = '• Note: ' . $notes;
    }
    $lines[] = '';
    $lines[] = 'Please join on time.';
    $lines[] = $company;

    return implode("\n", $lines);
}

function meeting_attend_email_html(array $meeting, string $attendeeName, string $slotLabel = ''): string
{
    $company = meeting_attend_h(meeting_attend_company_name());
    $when = meeting_attend_h(meeting_attend_format_kigali((string) ($meeting['meeting_at'] ?? '')));
    $title = meeting_attend_h((string) ($meeting['title'] ?? 'Meeting'));
    $url = meeting_attend_h((string) ($meeting['join_url'] ?? ''));
    $notes = trim((string) ($meeting['notes'] ?? ''));
    $name = meeting_attend_h($attendeeName !== '' ? $attendeeName : 'team');
    $html = '<div style="font-family:Arial,sans-serif;color:#111;line-height:1.5;max-width:560px">';
    $html .= '<p>Hello ' . $name . ',</p>';
    $html .= '<p>This is a meeting reminder from <strong>' . $company . '</strong>.</p>';
    if ($slotLabel !== '') {
        $html .= '<p style="display:inline-block;background:#ecfdf3;color:#166534;border:1px solid #bbf7d0;border-radius:999px;padding:4px 10px;font-size:12px;font-weight:700">'
            . meeting_attend_h($slotLabel) . '</p>';
    }
    $html .= '<p style="font-size:18px;font-weight:700;margin:0 0 8px">' . $title . '</p>';
    $html .= '<p style="margin:0 0 6px"><strong>When (Kigali):</strong> ' . $when . '</p>';
    $html .= '<p style="margin:0 0 12px"><strong>Join link:</strong><br><a href="' . $url . '">' . $url . '</a></p>';
    if ($notes !== '') {
        $html .= '<p><strong>Note:</strong> ' . meeting_attend_h($notes) . '</p>';
    }
    $html .= '<p><a href="' . $url . '" style="display:inline-block;background:#15803d;color:#fff;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:700">Join meeting</a></p>';
    $html .= '<p style="color:#64748b;font-size:13px">Reminders: twice a day starting 2 days before, then 1 hour and 10 minutes before the meeting.</p>';
    $html .= '<p>' . $company . '</p></div>';

    return $html;
}

/**
 * @return array{sent:bool,error:string,method:string}
 */
function meeting_attend_send_whatsapp(string $phoneRaw, string $body): array
{
    $empty = ['sent' => false, 'error' => '', 'method' => ''];
    xander_load_env_file();
    $token = xander_env_get('WHATSAPP_ACCESS_TOKEN');
    if ($token === '') {
        $token = xander_env_get('WHATSAPP_TOKEN');
    }
    $phoneId = xander_env_get('WHATSAPP_PHONE_NUMBER_ID');
    if ($token === '' || $phoneId === '') {
        $empty['error'] = 'WhatsApp is not configured.';
        return $empty;
    }
    $defaultCc = xander_env_get('WHATSAPP_DEFAULT_COUNTRY_CODE');
    if ($defaultCc === '') {
        $defaultCc = '250';
    }
    $to = xander_format_phone_for_whatsapp_e164($phoneRaw, $defaultCc);
    if ($to === null) {
        $empty['error'] = 'Invalid phone number.';
        return $empty;
    }
    $version = xander_env_get('META_GRAPH_VERSION');
    if ($version === '') {
        $version = 'v19.0';
    }
    $url = 'https://graph.facebook.com/' . rawurlencode($version) . '/' . rawurlencode($phoneId) . '/messages';
    // Prefer session text; empty template name skips template path.
    $res = xander_whatsapp_send_template_or_session($to, $url, $token, '', 'en', 0, [], $body);

    return [
        'sent' => !empty($res['sent']),
        'error' => (string) ($res['error'] ?? ''),
        'method' => (string) ($res['method'] ?? ''),
    ];
}

function meeting_attend_log(
    mysqli $conn,
    int $meetingId,
    int $attendeeId,
    string $channel,
    string $status,
    string $detail
): void {
    $detail = substr($detail, 0, 500);
    $st = $conn->prepare(
        'INSERT INTO meeting_attend_reminder_log (meeting_id, attendee_id, channel, status, detail)
         VALUES (?, ?, ?, ?, ?)'
    );
    if ($st) {
        $st->bind_param('iisss', $meetingId, $attendeeId, $channel, $status, $detail);
        $st->execute();
        $st->close();
    }
}

/**
 * Send reminders for one meeting (email + WhatsApp).
 * Uses smart slots unless $force (manual "Remind now").
 *
 * @return array{emails:int,whatsapp:int,skipped:bool,reason:string,slot?:string}
 */
function meeting_attend_send_meeting_reminders(mysqli $conn, array $meeting, bool $force = false): array
{
    $out = ['emails' => 0, 'whatsapp' => 0, 'skipped' => false, 'reason' => '', 'slot' => ''];
    $meetingId = (int) ($meeting['id'] ?? 0);
    if ($meetingId < 1 || (int) ($meeting['active'] ?? 0) !== 1) {
        $out['skipped'] = true;
        $out['reason'] = 'inactive';
        return $out;
    }
    $tzName = (string) ($meeting['timezone'] ?? MEETING_ATTEND_TZ);
    try {
        $meetingDt = new DateTime((string) $meeting['meeting_at'], new DateTimeZone($tzName));
    } catch (Throwable $e) {
        $out['skipped'] = true;
        $out['reason'] = 'bad_time';
        return $out;
    }
    $now = new DateTime('now', new DateTimeZone($tzName));
    // Stop reminding 30 minutes after start.
    $stopAt = (clone $meetingDt)->modify('+30 minutes');
    if (!$force && $now > $stopAt) {
        $out['skipped'] = true;
        $out['reason'] = 'ended';
        return $out;
    }

    $sentMap = meeting_attend_slots_sent_map($meeting);
    $slotLabel = 'Manual reminder';
    $slotKey = 'manual_' . $now->format('YmdHis');

    if (!$force) {
        $dueSlot = null;
        foreach (meeting_attend_build_slots($meetingDt) as $slot) {
            if (!empty($sentMap[$slot['key']])) {
                continue;
            }
            $windowEnd = (clone $slot['at'])->modify('+' . max(1, (int) $slot['window_minutes']) . ' minutes');
            // Due when we are at/after the slot time and still inside the delivery window.
            if ($now >= $slot['at'] && $now <= $windowEnd) {
                $dueSlot = $slot;
                break;
            }
            // Catch up: if we missed the window but never sent and meeting not started yet,
            // allow a late catch-up until meeting start for day slots only.
            if (
                $now > $windowEnd
                && $now < $meetingDt
                && str_starts_with((string) $slot['key'], 'day_')
            ) {
                $dueSlot = $slot;
                break;
            }
        }
        if ($dueSlot === null) {
            $out['skipped'] = true;
            $out['reason'] = 'no_slot_due';
            return $out;
        }
        $slotKey = (string) $dueSlot['key'];
        $slotLabel = (string) $dueSlot['label'];
        $out['slot'] = $slotLabel;
    }

    $attendees = meeting_attend_attendees($conn, $meetingId);
    foreach ($attendees as $attendee) {
        $attendeeId = (int) ($attendee['id'] ?? 0);
        $name = trim((string) ($attendee['display_name'] ?? ''));
        $email = strtolower(trim((string) ($attendee['email'] ?? '')));
        $phone = trim((string) ($attendee['phone'] ?? ''));

        if ((int) ($attendee['remind_email'] ?? 1) === 1 && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $subject = 'Meeting reminder (' . $slotLabel . '): '
                . (string) ($meeting['title'] ?? 'Meeting') . ' — '
                . meeting_attend_format_kigali((string) $meeting['meeting_at']);
            $ok = @sendSMTPMail($email, $subject, meeting_attend_email_html($meeting, $name, $slotLabel));
            meeting_attend_log(
                $conn,
                $meetingId,
                $attendeeId,
                'email',
                $ok ? 'sent' : 'failed',
                $ok ? ('slot:' . $slotKey) : 'send failed'
            );
            if ($ok) {
                $out['emails']++;
                $conn->query('UPDATE meeting_attend_attendees SET last_email_at = UTC_TIMESTAMP() WHERE id = ' . $attendeeId);
            }
        }

        if ((int) ($attendee['remind_whatsapp'] ?? 1) === 1 && $phone !== '') {
            $wa = meeting_attend_send_whatsapp($phone, meeting_attend_message_body($meeting, $name, $slotLabel));
            meeting_attend_log(
                $conn,
                $meetingId,
                $attendeeId,
                'whatsapp',
                !empty($wa['sent']) ? 'sent' : 'failed',
                !empty($wa['sent']) ? ('slot:' . $slotKey) : (string) ($wa['error'] ?? '')
            );
            if (!empty($wa['sent'])) {
                $out['whatsapp']++;
                $conn->query('UPDATE meeting_attend_attendees SET last_whatsapp_at = UTC_TIMESTAMP() WHERE id = ' . $attendeeId);
            }
        }
    }

    if (!$force) {
        meeting_attend_mark_slot_sent($conn, $meetingId, $slotKey, $sentMap);
    } else {
        $upd = $conn->prepare('UPDATE meeting_attend_meetings SET last_reminder_at = UTC_TIMESTAMP() WHERE id = ?');
        if ($upd) {
            $upd->bind_param('i', $meetingId);
            $upd->execute();
            $upd->close();
        }
    }

    return $out;
}

/**
 * Process all active meetings that are due for a reminder cycle.
 *
 * @return array{meetings:int,emails:int,whatsapp:int}
 */
function meeting_attend_process_due(mysqli $conn, bool $force = false): array
{
    meeting_attend_ensure_schema($conn);
    $totals = ['meetings' => 0, 'emails' => 0, 'whatsapp' => 0];
    $res = $conn->query('SELECT * FROM meeting_attend_meetings WHERE active = 1 ORDER BY meeting_at ASC LIMIT 100');
    if (!$res) {
        return $totals;
    }
    while ($row = $res->fetch_assoc()) {
        $result = meeting_attend_send_meeting_reminders($conn, $row, $force);
        if (!$result['skipped']) {
            $totals['meetings']++;
            $totals['emails'] += (int) $result['emails'];
            $totals['whatsapp'] += (int) $result['whatsapp'];
        }
    }

    return $totals;
}
