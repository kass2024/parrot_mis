<?php
declare(strict_types=1);

require_once __DIR__ . '/form17_application_status.php';

/**
 * Self-registration (post-payment) private-link applications.
 */

function pcvc_self_reg_upload_root(): string
{
    $root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'self_registration';
    if (!is_dir($root)) {
        @mkdir($root, 0755, true);
    }
    $ht = $root . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents(
            $ht,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n"
        );
    }
    return $root;
}

function pcvc_self_reg_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $conn->query(
        "CREATE TABLE IF NOT EXISTS `self_registrations` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `token` CHAR(64) NOT NULL,
            `status` ENUM('draft','submitted') NOT NULL DEFAULT 'draft',
            `full_name` VARCHAR(255) NOT NULL DEFAULT '',
            `date_of_birth` DATE NULL,
            `nationality` VARCHAR(120) NOT NULL DEFAULT '',
            `country_of_residence` VARCHAR(120) NOT NULL DEFAULT '',
            `destination_country` VARCHAR(120) NOT NULL DEFAULT '',
            `whatsapp` VARCHAR(80) NOT NULL DEFAULT '',
            `email` VARCHAR(190) NOT NULL DEFAULT '',
            `preferred_level` VARCHAR(160) NOT NULL DEFAULT '',
            `field_choice_1` VARCHAR(200) NOT NULL DEFAULT '',
            `field_choice_2` VARCHAR(200) NOT NULL DEFAULT '',
            `field_choice_3` VARCHAR(200) NOT NULL DEFAULT '',
            `field_choice_4` VARCHAR(200) NOT NULL DEFAULT '',
            `field_choice_5` VARCHAR(200) NOT NULL DEFAULT '',
            `other_field_specify` VARCHAR(255) NOT NULL DEFAULT '',
            `highest_education` VARCHAR(160) NOT NULL DEFAULT '',
            `previous_field` VARCHAR(200) NOT NULL DEFAULT '',
            `graduation_year` VARCHAR(20) NOT NULL DEFAULT '',
            `final_grade` VARCHAR(80) NOT NULL DEFAULT '',
            `preferred_language` VARCHAR(80) NOT NULL DEFAULT '',
            `preferred_intake` VARCHAR(160) NOT NULL DEFAULT '',
            `preferred_institution` VARCHAR(200) NOT NULL DEFAULT '',
            `preferred_province` VARCHAR(120) NOT NULL DEFAULT '',
            `sponsor` VARCHAR(120) NOT NULL DEFAULT '',
            `ready_to_pay` VARCHAR(10) NOT NULL DEFAULT '',
            `visa_refused` VARCHAR(10) NOT NULL DEFAULT '',
            `travel_with_family` VARCHAR(10) NOT NULL DEFAULT '',
            `referring_agent` VARCHAR(200) NOT NULL DEFAULT '',
            `declaration_accepted` TINYINT(1) NOT NULL DEFAULT 0,
            `created_by_admin_id` INT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            `submitted_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_self_reg_token` (`token`),
            KEY `idx_self_reg_status` (`status`),
            KEY `idx_self_reg_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $conn->query(
        "CREATE TABLE IF NOT EXISTS `self_registration_documents` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `registration_id` INT UNSIGNED NOT NULL,
            `doc_key` VARCHAR(64) NOT NULL,
            `original_name` VARCHAR(255) NOT NULL DEFAULT '',
            `stored_name` VARCHAR(255) NOT NULL DEFAULT '',
            `mime` VARCHAR(120) NOT NULL DEFAULT '',
            `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
            `uploaded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_self_reg_doc` (`registration_id`, `doc_key`),
            KEY `idx_self_reg_doc_reg` (`registration_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Workflow columns (safe to re-run)
    $cols = [
        'source' => "ALTER TABLE `self_registrations` ADD COLUMN `source` VARCHAR(20) NOT NULL DEFAULT 'link' AFTER `status`",
        'followup_status' => "ALTER TABLE `self_registrations` ADD COLUMN `followup_status` VARCHAR(40) NOT NULL DEFAULT 'new' AFTER `source`",
        'assigned_to_admin_id' => "ALTER TABLE `self_registrations` ADD COLUMN `assigned_to_admin_id` INT NULL AFTER `created_by_admin_id`",
        'assigned_by_admin_id' => "ALTER TABLE `self_registrations` ADD COLUMN `assigned_by_admin_id` INT NULL AFTER `assigned_to_admin_id`",
        'assigned_at' => "ALTER TABLE `self_registrations` ADD COLUMN `assigned_at` DATETIME NULL AFTER `assigned_by_admin_id`",
        'followup_notes' => "ALTER TABLE `self_registrations` ADD COLUMN `followup_notes` TEXT NULL AFTER `assigned_at`",
        'referred_by_admin_id' => "ALTER TABLE `self_registrations` ADD COLUMN `referred_by_admin_id` INT NULL AFTER `followup_notes`",
        'student_application_id' => "ALTER TABLE `self_registrations` ADD COLUMN `student_application_id` INT NULL AFTER `referred_by_admin_id`, ADD KEY `idx_self_reg_student_app_id` (`student_application_id`)",
        'parent_registration_id' => "ALTER TABLE `self_registrations` ADD COLUMN `parent_registration_id` INT UNSIGNED NULL AFTER `student_application_id`, ADD KEY `idx_self_reg_parent_id` (`parent_registration_id`)",
    ];
    foreach ($cols as $name => $sql) {
        $chk = $conn->query("SHOW COLUMNS FROM `self_registrations` LIKE '{$name}'");
        if ($chk && $chk->num_rows === 0) {
            @$conn->query($sql);
        }
        if ($chk instanceof mysqli_result) {
            $chk->free();
        }
    }

    // Relate student_applications back to self_registrations
    $chkSa = $conn->query("SHOW COLUMNS FROM `student_applications` LIKE 'self_registration_id'");
    if ($chkSa && $chkSa->num_rows === 0) {
        @$conn->query(
            "ALTER TABLE `student_applications`
             ADD COLUMN `self_registration_id` INT UNSIGNED NULL DEFAULT NULL,
             ADD KEY `idx_sa_self_reg_id` (`self_registration_id`)"
        );
    }
    if ($chkSa instanceof mysqli_result) {
        $chkSa->free();
    }
}

/**
 * Split a full name into [first_name, middle_name, last_name].
 *
 * @return array{0:string,1:string,2:string}
 */
function pcvc_self_reg_split_name(string $fullName): array
{
    $clean = trim((string) preg_replace('/\s+/', ' ', $fullName));
    if ($clean === '') {
        return ['', '', ''];
    }
    $parts = explode(' ', $clean);
    if (count($parts) === 1) {
        return [mb_substr($parts[0], 0, 100), '', ''];
    }
    $first = array_shift($parts);
    $last = array_pop($parts);
    $middle = $parts !== [] ? implode(' ', $parts) : '';
    return [
        mb_substr($first, 0, 100),
        mb_substr($middle, 0, 100),
        mb_substr($last, 0, 100),
    ];
}

/**
 * Sync one submitted self_registrations row into student_applications so it appears
 * in Student Application Report and stays related in both directions.
 */
function pcvc_self_reg_sync_to_student_application(mysqli $conn, int $registrationId): ?int
{
    pcvc_self_reg_ensure_schema($conn);
    $reg = pcvc_self_reg_find_by_id($conn, $registrationId);
    if (!$reg || ($reg['status'] ?? '') !== 'submitted') {
        return null;
    }

    [$firstName, $middleName, $lastName] = pcvc_self_reg_split_name((string) ($reg['full_name'] ?? ''));
    $email = mb_substr(trim((string) ($reg['email'] ?? '')), 0, 100);
    $phone = mb_substr(trim((string) ($reg['whatsapp'] ?? '')), 0, 20);
    $dob = trim((string) ($reg['date_of_birth'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
        $dob = null;
    }
    $nationality = mb_substr(trim((string) ($reg['nationality'] ?? '')), 0, 100);
    $residence = mb_substr(trim((string) ($reg['country_of_residence'] ?? '')), 0, 100);
    $destination = trim((string) ($reg['destination_country'] ?? ''));
    $intendedLevel = trim((string) ($reg['preferred_level'] ?? ''));
    $language = mb_substr(trim((string) ($reg['preferred_language'] ?? '')), 0, 20);
    $sponsor = mb_substr(trim((string) ($reg['sponsor'] ?? '')), 0, 50);
    $visaRefused = trim((string) ($reg['visa_refused'] ?? ''));
    $visaRejection = ($visaRefused === 'Yes' || $visaRefused === 'No') ? $visaRefused : null;
    $prevInst = mb_substr(trim((string) ($reg['preferred_institution'] ?? '')), 0, 255);
    $prefProvince = mb_substr(trim((string) ($reg['preferred_province'] ?? '')), 0, 100);

    // Resolve assigned staff/agent/company admin ID
    $assignedId = (int) ($reg['assigned_to_admin_id'] ?? 0);
    if ($assignedId <= 0) {
        $assignedId = (int) ($reg['referred_by_admin_id'] ?? 0);
    }
    if ($assignedId <= 0) {
        $assignedId = (int) ($reg['created_by_admin_id'] ?? 0);
    }
    $assignedIdOrNull = $assignedId > 0 ? $assignedId : null;

    // Resolve agent_first_name / agent_last_name / agent_email from admins
    $agentFirst = '';
    $agentLast = '';
    $agentEmail = '';
    if ($assignedId > 0) {
        $stAdm = $conn->prepare('SELECT full_name, first_name, last_name, username, email FROM admins WHERE id = ? LIMIT 1');
        if ($stAdm) {
            $stAdm->bind_param('i', $assignedId);
            $stAdm->execute();
            $adm = $stAdm->get_result()->fetch_assoc();
            $stAdm->close();
            if ($adm) {
                $agentEmail = mb_substr(trim((string) ($adm['email'] ?? '')), 0, 100);
                $af = trim((string) ($adm['first_name'] ?? ''));
                $al = trim((string) ($adm['last_name'] ?? ''));
                if ($af === '' && $al === '') {
                    $fn = trim((string) ($adm['full_name'] ?? ''));
                    if ($fn === '') {
                        $fn = trim((string) ($adm['username'] ?? ''));
                    }
                    [$af, , $al] = pcvc_self_reg_split_name($fn);
                }
                $agentFirst = mb_substr($af, 0, 100);
                $agentLast = mb_substr($al, 0, 100);
            }
        }
    }
    if ($agentFirst === '' && trim((string) ($reg['referring_agent'] ?? '')) !== '') {
        [$agentFirst, , $agentLast] = pcvc_self_reg_split_name((string) $reg['referring_agent']);
    }

    // Build structured comments with self-registration details
    $fields = [];
    for ($i = 1; $i <= 5; $i++) {
        $fv = trim((string) ($reg['field_choice_' . $i] ?? ''));
        if ($fv !== '') {
            $fields[] = $i . '. ' . $fv;
        }
    }
    if (trim((string) ($reg['other_field_specify'] ?? '')) !== '') {
        $fields[] = 'Other: ' . trim((string) $reg['other_field_specify']);
    }
    $commentLines = ['Source: Self Registration (#' . $registrationId . ')'];
    if ($fields !== []) {
        $commentLines[] = 'Field Choices: ' . implode('; ', $fields);
    }
    if (trim((string) ($reg['highest_education'] ?? '')) !== '') {
        $commentLines[] = 'Highest Education: ' . trim((string) $reg['highest_education']);
    }
    if (trim((string) ($reg['previous_field'] ?? '')) !== '') {
        $commentLines[] = 'Previous Field: ' . trim((string) $reg['previous_field']);
    }
    if (trim((string) ($reg['graduation_year'] ?? '')) !== '' || trim((string) ($reg['final_grade'] ?? '')) !== '') {
        $commentLines[] = 'Graduation / Grade: ' . trim((string) ($reg['graduation_year'] ?? '')) . ' / ' . trim((string) ($reg['final_grade'] ?? ''));
    }
    if (trim((string) ($reg['preferred_intake'] ?? '')) !== '') {
        $commentLines[] = 'Preferred Intake: ' . trim((string) $reg['preferred_intake']);
    }
    if ($prevInst !== '') {
        $commentLines[] = 'Preferred Institution: ' . $prevInst;
    }
    if ($prefProvince !== '') {
        $commentLines[] = 'Preferred Province: ' . $prefProvince;
    }
    if ($residence !== '') {
        $commentLines[] = 'Country of Residence: ' . $residence;
    }
    if (trim((string) ($reg['ready_to_pay'] ?? '')) !== '') {
        $commentLines[] = 'Ready to Pay: ' . trim((string) $reg['ready_to_pay']);
    }
    if (trim((string) ($reg['travel_with_family'] ?? '')) !== '') {
        $commentLines[] = 'Travel with Family: ' . trim((string) $reg['travel_with_family']);
    }
    if (trim((string) ($reg['followup_notes'] ?? '')) !== '') {
        $commentLines[] = 'Follow-up Notes: ' . trim((string) $reg['followup_notes']);
    }
    $commentsText = implode("\n", $commentLines);

    // Map uploaded self-registration documents to student_applications document columns
    $token = (string) ($reg['token'] ?? '');
    $docs = pcvc_self_reg_documents_map($conn, $registrationId);
    $docPath = static function (string $key) use ($docs, $token): ?string {
        if ($token === '' || empty($docs[$key]['stored_name'])) {
            return null;
        }
        return 'uploads/self_registration/' . $token . '/' . $docs[$key]['stored_name'];
    };
    $paymentProof = $docPath('payment_proof');
    $passportDoc = $docPath('passport');
    $diplomaDoc = $docPath('diplomas');
    $transcriptPath = $docPath('transcripts');
    $transcriptsJson = $transcriptPath !== null ? json_encode([$transcriptPath], JSON_UNESCAPED_SLASHES) : null;
    $cvDoc = $docPath('cv');
    $birthDoc = $docPath('birth_certificate');
    $langDoc = $docPath('language_certificate');

    // Locate existing linked student_applications row
    $existingAppId = (int) ($reg['student_application_id'] ?? 0);
    if ($existingAppId > 0) {
        $chkEx = $conn->prepare('SELECT id FROM student_applications WHERE id = ? LIMIT 1');
        if ($chkEx) {
            $chkEx->bind_param('i', $existingAppId);
            $chkEx->execute();
            $foundEx = $chkEx->get_result()->fetch_assoc();
            $chkEx->close();
            if (!$foundEx) {
                $existingAppId = 0;
            }
        }
    }
    if ($existingAppId <= 0) {
        $chkBySr = $conn->prepare('SELECT id FROM student_applications WHERE self_registration_id = ? LIMIT 1');
        if ($chkBySr) {
            $chkBySr->bind_param('i', $registrationId);
            $chkBySr->execute();
            $rowBySr = $chkBySr->get_result()->fetch_assoc();
            $chkBySr->close();
            if ($rowBySr) {
                $existingAppId = (int) $rowBySr['id'];
            }
        }
    }

    $submittedAt = trim((string) ($reg['submitted_at'] ?? ''));
    if ($submittedAt === '') {
        $submittedAt = trim((string) ($reg['created_at'] ?? ''));
    }
    $appDate = $submittedAt !== '' ? substr($submittedAt, 0, 10) : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $appDate)) {
        $appDate = date('Y-m-d');
    }

    if ($existingAppId > 0) {
        $stUpd = $conn->prepare(
            "UPDATE student_applications
             SET self_registration_id = ?,
                 first_name = ?,
                 middle_name = ?,
                 last_name = ?,
                 email = ?,
                 phone_number = ?,
                 dob = ?,
                 nationality = ?,
                 destination = ?,
                 intended_study_level = ?,
                 language_of_instruction = ?,
                 paying_tuition_fees = ?,
                 visa_rejection = ?,
                 assigned_to_admin_id = ?,
                 agent_first_name = ?,
                 agent_last_name = ?,
                 agent_email = ?,
                 comments = ?,
                 payment_proof = COALESCE(NULLIF(payment_proof, ''), ?),
                 valid_passport = COALESCE(NULLIF(valid_passport, ''), ?),
                 high_school_degree = COALESCE(NULLIF(high_school_degree, ''), ?),
                 degree_transcripts = CASE
                     WHEN degree_transcripts IS NULL OR degree_transcripts = '' OR degree_transcripts = '[]' THEN ?
                     ELSE degree_transcripts
                 END,
                 cv_resume = COALESCE(NULLIF(cv_resume, ''), ?),
                 birth_certificate = COALESCE(NULLIF(birth_certificate, ''), ?),
                 english_certificate = COALESCE(NULLIF(english_certificate, ''), ?)
             WHERE id = ?
             LIMIT 1"
        );
        if ($stUpd) {
            $stUpd->bind_param(
                'issssssssssssisssssssssssi',
                $registrationId,
                $firstName,
                $middleName,
                $lastName,
                $email,
                $phone,
                $dob,
                $nationality,
                $destination,
                $intendedLevel,
                $language,
                $sponsor,
                $visaRejection,
                $assignedIdOrNull,
                $agentFirst,
                $agentLast,
                $agentEmail,
                $commentsText,
                $paymentProof,
                $passportDoc,
                $diplomaDoc,
                $transcriptsJson,
                $cvDoc,
                $birthDoc,
                $langDoc,
                $existingAppId
            );
            $stUpd->execute();
            $stUpd->close();
        }
        $stLink = $conn->prepare('UPDATE self_registrations SET student_application_id = ? WHERE id = ? LIMIT 1');
        if ($stLink) {
            $stLink->bind_param('ii', $existingAppId, $registrationId);
            $stLink->execute();
            $stLink->close();
        }
        pcvc_self_reg_sync_extra_docs_to_application($conn, $existingAppId, $docPath);
        return $existingAppId;
    }

    $userId = 'SR-' . $registrationId;
    $appCode = 'SR-' . str_pad((string) $registrationId, 5, '0', STR_PAD_LEFT);
    $stIns = $conn->prepare(
        "INSERT INTO student_applications (
            self_registration_id, user_id, application_id,
            first_name, middle_name, last_name, email, phone_number, dob,
            nationality, country_of_birth, state_province,
            application_date, destination, intended_study_level, language_of_instruction,
            paying_tuition_fees, visa_rejection,
            assigned_to_admin_id, agent_first_name, agent_last_name, agent_email,
            comments, submitted,
            payment_proof, valid_passport, high_school_degree, degree_transcripts,
            cv_resume, birth_certificate, english_certificate, created_at
        ) VALUES (
            ?, ?, ?,
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?,
            ?, ?, ?, ?,
            ?, 1,
            ?, ?, ?, ?,
            ?, ?, ?, COALESCE(NULLIF(?, ''), NOW())
        )"
    );
    if (!$stIns) {
        return null;
    }
    $stIns->bind_param(
        'isssssssssssssssssissssssssssss',
        $registrationId,
        $userId,
        $appCode,
        $firstName,
        $middleName,
        $lastName,
        $email,
        $phone,
        $dob,
        $nationality,
        $residence,
        $prefProvince,
        $appDate,
        $destination,
        $intendedLevel,
        $language,
        $sponsor,
        $visaRejection,
        $assignedIdOrNull,
        $agentFirst,
        $agentLast,
        $agentEmail,
        $commentsText,
        $paymentProof,
        $passportDoc,
        $diplomaDoc,
        $transcriptsJson,
        $cvDoc,
        $birthDoc,
        $langDoc,
        $submittedAt
    );
    $ok = $stIns->execute();
    $newAppId = $ok ? (int) $conn->insert_id : 0;
    $stIns->close();

    if ($newAppId > 0) {
        $stLink = $conn->prepare('UPDATE self_registrations SET student_application_id = ? WHERE id = ? LIMIT 1');
        if ($stLink) {
            $stLink->bind_param('ii', $newAppId, $registrationId);
            $stLink->execute();
            $stLink->close();
        }
        pcvc_self_reg_sync_extra_docs_to_application($conn, $newAppId, $docPath);
        return $newAppId;
    }

    return null;
}

/**
 * Sync the additional 7 document slots (Master's, Bachelor's, Secondary Reports, A-Level, SOP, Recommendations)
 * from self_registration_documents into student_applications without overwriting existing uploads.
 */
function pcvc_self_reg_sync_extra_docs_to_application(mysqli $conn, int $appId, callable $docPath): void
{
    require_once __DIR__ . '/application_documents_admin.php';
    pcvc_app_ensure_document_columns($conn);

    $singleMap = [
        'masters_certificate'         => 'masters_certificate',
        'bachelors_degree'            => 'bachelors_degree',
        'advanced_level_certificates' => 'advanced_level_certificates',
        'personal_statement'          => 'personal_statement',
        'recommendation_letters'      => 'recommendation_letters',
    ];
    foreach ($singleMap as $srKey => $col) {
        $p = $docPath($srKey);
        if (is_string($p) && $p !== '') {
            $st = $conn->prepare("UPDATE student_applications SET `{$col}` = COALESCE(NULLIF(`{$col}`, ''), ?) WHERE id = ? LIMIT 1");
            if ($st) {
                $st->bind_param('si', $p, $appId);
                $st->execute();
                $st->close();
            }
        }
    }

    $multiMap = [
        'masters_transcripts'      => 'masters_transcripts',
        'secondary_school_reports' => 'secondary_school_reports',
    ];
    foreach ($multiMap as $srKey => $col) {
        $p = $docPath($srKey);
        if (is_string($p) && $p !== '') {
            $json = json_encode([$p], JSON_UNESCAPED_SLASHES);
            $st = $conn->prepare(
                "UPDATE student_applications
                 SET `{$col}` = CASE
                     WHEN `{$col}` IS NULL OR `{$col}` = '' OR `{$col}` = '[]' THEN ?
                     ELSE `{$col}`
                 END
                 WHERE id = ? LIMIT 1"
            );
            if ($st) {
                $st->bind_param('si', $json, $appId);
                $st->execute();
                $st->close();
            }
        }
    }
}

/**
 * Backfill any submitted self_registrations not yet linked to student_applications.
 */
function pcvc_self_reg_sync_all_submitted(mysqli $conn): int
{
    pcvc_self_reg_ensure_schema($conn);
    $res = $conn->query(
        "SELECT sr.id
         FROM self_registrations sr
         LEFT JOIN student_applications sa ON sa.id = sr.student_application_id
         WHERE sr.status = 'submitted'
           AND (sr.student_application_id IS NULL OR sr.student_application_id = 0 OR sa.id IS NULL)
         ORDER BY sr.id ASC"
    );
    if (!$res) {
        return 0;
    }
    $count = 0;
    while ($row = $res->fetch_assoc()) {
        $rid = (int) ($row['id'] ?? 0);
        if ($rid > 0 && pcvc_self_reg_sync_to_student_application($conn, $rid) !== null) {
            $count++;
        }
    }
    $res->free();
    return $count;
}

/**
 * Display name for staff / agent / company account used on referral links.
 */
function pcvc_self_reg_admin_label(mysqli $conn, int $adminId): string
{
    if ($adminId <= 0) {
        return '';
    }
    $stmt = $conn->prepare(
        'SELECT full_name, username, role, email FROM admins WHERE id = ? LIMIT 1'
    );
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return '';
    }
    $name = trim((string) ($row['full_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($row['username'] ?? ''));
    }
    if ($name === '') {
        $name = trim((string) ($row['email'] ?? ''));
    }
    $role = trim((string) ($row['role'] ?? ''));
    if ($name !== '' && $role !== '' && stripos($name, $role) === false) {
        // Keep clean name only for the student-facing field.
        return $name;
    }
    return $name;
}

/** Stable per-account student link (same URL every time for that account). */
function pcvc_self_reg_referral_url(int $adminId): string
{
    $base = pcvc_self_reg_fixed_public_url();
    if ($adminId <= 0) {
        return $base;
    }
    return $base . '?ref=' . $adminId;
}

/** @return array<string, string> */
function pcvc_self_reg_followup_statuses(): array
{
    return [
        'new' => 'New',
        'assigned' => 'Assigned',
        'in_progress' => 'In progress',
        'contacted' => 'Contacted',
        'waiting_documents' => 'Waiting documents',
        'under_review' => 'Under review',
        'offer_received' => 'Offer received',
        'closed' => 'Closed',
        'cancelled' => 'Cancelled',
    ];
}

function pcvc_self_reg_is_valid_followup_status(string $key): bool
{
    return array_key_exists($key, pcvc_self_reg_followup_statuses());
}

/**
 * Staff + agents available for transfer.
 *
 * @return list<array{id:int,full_name:string,role:string}>
 */
function pcvc_self_reg_assignable_users(mysqli $conn): array
{
    $rows = [];
    $sql = "SELECT id, full_name, username, role
            FROM admins
            WHERE REPLACE(REPLACE(REPLACE(LOWER(TRIM(COALESCE(role,''))),' ',''),'_',''),'-','')
                  IN ('staff','staffadmin','accountant','admission_manager','admissionmanager','agent')
            ORDER BY full_name ASC, username ASC";
    $res = $conn->query($sql);
    if (!$res) {
        return $rows;
    }
    while ($row = $res->fetch_assoc()) {
        $name = trim((string) ($row['full_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($row['username'] ?? '')) ?: ('User #' . (int) $row['id']);
        }
        $rows[] = [
            'id' => (int) $row['id'],
            'full_name' => $name,
            'role' => (string) ($row['role'] ?? ''),
        ];
    }
    return $rows;
}

/** @return array{total:int,draft:int,submitted:int,unassigned:int,assigned:int,in_progress:int,waiting_documents:int,closed:int} */
function pcvc_self_reg_kpis(mysqli $conn, ?int $scopeAdminId = null): array
{
    pcvc_self_reg_ensure_schema($conn);
    $kpi = [
        'total' => 0,
        'draft' => 0,
        'submitted' => 0,
        'unassigned' => 0,
        'assigned' => 0,
        'in_progress' => 0,
        'waiting_documents' => 0,
        'closed' => 0,
    ];
    $scope = ($scopeAdminId !== null && $scopeAdminId > 0) ? $scopeAdminId : 0;
    if ($scope > 0) {
        $stmt = $conn->prepare(
            "SELECT
                SUM(status = 'submitted') AS total,
                SUM(status = 'draft') AS draft,
                SUM(status = 'submitted') AS submitted,
                SUM(status = 'submitted' AND (assigned_to_admin_id IS NULL OR assigned_to_admin_id = 0)) AS unassigned,
                SUM(status = 'submitted' AND assigned_to_admin_id IS NOT NULL AND assigned_to_admin_id > 0) AS assigned,
                SUM(status = 'submitted' AND followup_status = 'in_progress') AS in_progress,
                SUM(status = 'submitted' AND followup_status = 'waiting_documents') AS waiting_documents,
                SUM(status = 'submitted' AND followup_status IN ('closed','cancelled')) AS closed
             FROM self_registrations
             WHERE assigned_to_admin_id = ? OR referred_by_admin_id = ?"
        );
        if ($stmt) {
            $stmt->bind_param('ii', $scope, $scope);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
            if ($row) {
                foreach ($kpi as $k => $_) {
                    $kpi[$k] = (int) ($row[$k] ?? 0);
                }
            }
        }
        return $kpi;
    }
    // Dashboard KPIs / list focus on submitted applications only.
    $res = $conn->query(
        "SELECT
            SUM(status = 'submitted') AS total,
            SUM(status = 'draft') AS draft,
            SUM(status = 'submitted') AS submitted,
            SUM(status = 'submitted' AND (assigned_to_admin_id IS NULL OR assigned_to_admin_id = 0)) AS unassigned,
            SUM(status = 'submitted' AND assigned_to_admin_id IS NOT NULL AND assigned_to_admin_id > 0) AS assigned,
            SUM(status = 'submitted' AND followup_status = 'in_progress') AS in_progress,
            SUM(status = 'submitted' AND followup_status = 'waiting_documents') AS waiting_documents,
            SUM(status = 'submitted' AND followup_status IN ('closed','cancelled')) AS closed
         FROM self_registrations"
    );
    if ($res && ($row = $res->fetch_assoc())) {
        foreach ($kpi as $k => $_) {
            $kpi[$k] = (int) ($row[$k] ?? 0);
        }
    }
    return $kpi;
}

/** Attach / refresh referral attribution on an existing draft. */
function pcvc_self_reg_apply_referral(
    mysqli $conn,
    int $registrationId,
    int $referredByAdminId,
    string $referringAgentName = ''
): void {
    if ($registrationId <= 0 || $referredByAdminId <= 0) {
        return;
    }
    $refName = mb_substr(trim($referringAgentName), 0, 200);
    if ($refName === '') {
        $refName = pcvc_self_reg_admin_label($conn, $referredByAdminId);
    }
    $stmt = $conn->prepare(
        "UPDATE self_registrations
         SET referred_by_admin_id = ?,
             referring_agent = ?,
             assigned_to_admin_id = COALESCE(NULLIF(assigned_to_admin_id, 0), ?),
             assigned_at = COALESCE(assigned_at, NOW()),
             followup_status = IF(followup_status = 'new' OR followup_status = '' OR followup_status IS NULL, 'assigned', followup_status)
         WHERE id = ? AND status = 'draft'
         LIMIT 1"
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('isii', $referredByAdminId, $refName, $referredByAdminId, $registrationId);
    $stmt->execute();
    $stmt->close();
}

/**
 * HQ-wide Self Registration access: superadmin or Admission Manager
 * (never while switched into a company partner view).
 */
function pcvc_self_reg_has_hq_access(mysqli $conn): bool
{
    if (function_exists('pcvc_company_view_limits_data') && pcvc_company_view_limits_data()) {
        return false;
    }
    if (function_exists('pcvc_current_user_is_superadmin') && pcvc_current_user_is_superadmin($conn)) {
        return true;
    }
    if (function_exists('pcvc_current_user_is_admission_manager') && pcvc_current_user_is_admission_manager($conn)) {
        return true;
    }

    return false;
}

function pcvc_self_reg_can_access_row(array $row, int $adminId, bool $isSuper): bool
{
    if ($isSuper) {
        return true;
    }
    if ($adminId <= 0) {
        return false;
    }
    return (int) ($row['assigned_to_admin_id'] ?? 0) === $adminId
        || (int) ($row['referred_by_admin_id'] ?? 0) === $adminId;
}

/**
 * @return list<array>
 */
function pcvc_self_reg_list_applications(
    mysqli $conn,
    ?int $assignedTo = null,
    string $filter = 'all',
    int $limit = 200,
    ?int $referredBy = null
): array {
    pcvc_self_reg_ensure_schema($conn);
    $limit = max(1, min(500, $limit));
    $where = ['1=1'];
    $types = '';
    $params = [];

    // Never list non-submitted drafts in the dashboard.
    $where[] = "r.status = 'submitted'";

    if ($assignedTo !== null && $assignedTo > 0 && $referredBy !== null && $referredBy > 0) {
        $where[] = '(r.assigned_to_admin_id = ? OR r.referred_by_admin_id = ?)';
        $types .= 'ii';
        $params[] = $assignedTo;
        $params[] = $referredBy;
    } elseif ($assignedTo !== null && $assignedTo > 0) {
        $where[] = 'r.assigned_to_admin_id = ?';
        $types .= 'i';
        $params[] = $assignedTo;
    } elseif ($referredBy !== null && $referredBy > 0) {
        $where[] = 'r.referred_by_admin_id = ?';
        $types .= 'i';
        $params[] = $referredBy;
    }
    if ($filter === 'unassigned') {
        $where[] = '(r.assigned_to_admin_id IS NULL OR r.assigned_to_admin_id = 0)';
    } elseif ($filter === 'assigned') {
        $where[] = 'r.assigned_to_admin_id IS NOT NULL AND r.assigned_to_admin_id > 0';
    } elseif ($filter === 'closed') {
        $where[] = "r.followup_status IN ('closed','cancelled')";
    } elseif (pcvc_self_reg_is_valid_followup_status($filter)) {
        $where[] = 'r.followup_status = ?';
        $types .= 's';
        $params[] = $filter;
    }

    $sql = 'SELECT r.*,
                   a.full_name AS assignee_name,
                   a.role AS assignee_role,
                   b.full_name AS created_by_name
            FROM self_registrations r
            LEFT JOIN admins a ON a.id = r.assigned_to_admin_id
            LEFT JOIN admins b ON b.id = r.created_by_admin_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY r.id DESC
            LIMIT ' . $limit;

    $rows = [];
    if ($types === '') {
        $res = $conn->query($sql);
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return $rows;
    }
    $bind = [];
    $bind[] = &$types;
    foreach ($params as $k => $v) {
        $bind[] = &$params[$k];
    }
    call_user_func_array([$stmt, 'bind_param'], $bind);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

function pcvc_self_reg_find_by_id(mysqli $conn, int $id): ?array
{
    pcvc_self_reg_ensure_schema($conn);
    if ($id <= 0) {
        return null;
    }
    $stmt = $conn->prepare('SELECT * FROM self_registrations WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function pcvc_self_reg_transfer(
    mysqli $conn,
    int $registrationId,
    int $assigneeId,
    int $byAdminId,
    string $notes = ''
): void {
    pcvc_self_reg_ensure_schema($conn);
    $assigneeId = max(0, $assigneeId);
    $notes = mb_substr(trim($notes), 0, 2000);

    // Validate assignee is staff/agent
    $okUser = false;
    foreach (pcvc_self_reg_assignable_users($conn) as $u) {
        if ((int) $u['id'] === $assigneeId) {
            $okUser = true;
            break;
        }
    }
    if (!$okUser) {
        throw new InvalidArgumentException('Selected staff/agent is not assignable.');
    }

    $stmt = $conn->prepare(
        "UPDATE self_registrations
         SET assigned_to_admin_id = ?,
             assigned_by_admin_id = ?,
             assigned_at = NOW(),
             followup_status = CASE
                 WHEN followup_status IN ('new','') THEN 'assigned'
                 ELSE followup_status
             END,
             followup_notes = CASE
                 WHEN ? = '' THEN followup_notes
                 WHEN followup_notes IS NULL OR followup_notes = '' THEN ?
                 ELSE CONCAT(followup_notes, '\n', ?)
             END
         WHERE id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        throw new RuntimeException('Transfer prepare failed: ' . $conn->error);
    }
    $stmt->bind_param('iiissi', $assigneeId, $byAdminId, $notes, $notes, $notes, $registrationId);
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Transfer failed: ' . $err);
    }
    $stmt->close();

    pcvc_self_reg_sync_to_student_application($conn, $registrationId);
}

function pcvc_self_reg_delete(mysqli $conn, int $registrationId): void
{
    pcvc_self_reg_ensure_schema($conn);
    $reg = pcvc_self_reg_find_by_id($conn, $registrationId);
    if (!$reg) {
        throw new InvalidArgumentException('Application not found.');
    }

    $token = (string) ($reg['token'] ?? '');
    $docs = pcvc_self_reg_documents_map($conn, $registrationId);
    $dir = $token !== ''
        ? (pcvc_self_reg_upload_root() . DIRECTORY_SEPARATOR . $token)
        : '';

    foreach ($docs as $doc) {
        $stored = (string) ($doc['stored_name'] ?? '');
        if ($dir !== '' && $stored !== '') {
            $path = $dir . DIRECTORY_SEPARATOR . $stored;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    $stmtDocs = $conn->prepare('DELETE FROM self_registration_documents WHERE registration_id = ?');
    if ($stmtDocs) {
        $stmtDocs->bind_param('i', $registrationId);
        $stmtDocs->execute();
        $stmtDocs->close();
    }

    $stmt = $conn->prepare('DELETE FROM self_registrations WHERE id = ? LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException('Delete prepare failed: ' . $conn->error);
    }
    $stmt->bind_param('i', $registrationId);
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Delete failed: ' . $err);
    }
    $stmt->close();

    $stDelSa = $conn->prepare('DELETE FROM student_applications WHERE self_registration_id = ? LIMIT 1');
    if ($stDelSa) {
        $stDelSa->bind_param('i', $registrationId);
        $stDelSa->execute();
        $stDelSa->close();
    }

    if ($dir !== '' && is_dir($dir)) {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }
}

function pcvc_self_reg_update_followup(
    mysqli $conn,
    int $registrationId,
    string $status,
    string $notes = ''
): void {
    pcvc_self_reg_ensure_schema($conn);
    if (!pcvc_self_reg_is_valid_followup_status($status)) {
        throw new InvalidArgumentException('Invalid follow-up status.');
    }
    $notes = mb_substr(trim($notes), 0, 2000);
    $stmt = $conn->prepare(
        "UPDATE self_registrations
         SET followup_status = ?,
             followup_notes = CASE
                 WHEN ? = '' THEN followup_notes
                 WHEN followup_notes IS NULL OR followup_notes = '' THEN ?
                 ELSE CONCAT(followup_notes, '\n', ?)
             END
         WHERE id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        throw new RuntimeException('Status update prepare failed.');
    }
    $stmt->bind_param('ssssi', $status, $notes, $notes, $notes, $registrationId);
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Status update failed: ' . $err);
    }
    $stmt->close();

    pcvc_self_reg_sync_to_student_application($conn, $registrationId);
}

/** @return list<string> */
function pcvc_self_reg_study_levels(): array
{
    return [
        'Kindergarten',
        'Primary School',
        'Secondary / High School',
        'Short Professional Courses',
        'Professional Training Courses',
        'Technical and Vocational Training',
        'English / French Language Courses',
        'Certificate',
        'Attestation of College Studies (AEC)',
        'Diploma of Vocational Studies (DEP)',
        'Diploma of College Studies (DEC)',
        'College Diploma',
        'Advanced Diploma',
        'Associate Degree',
        "Bachelor's Degree",
        'Postgraduate Certificate',
        'Postgraduate Diploma',
        "Master's Degree",
        'PhD / Doctorate',
    ];
}

/** @return list<string> */
function pcvc_self_reg_fields_of_study(): array
{
    return [
        'Accounting and Finance',
        'Agriculture and Agricultural Sciences',
        'Architecture and Urban Planning',
        'Artificial Intelligence and Machine Learning',
        'Automotive Engineering and Technology',
        'Aviation and Aeronautical Engineering',
        'Banking and Insurance',
        'Biomedical and Biotechnology Sciences',
        'Business Administration and Management',
        'Chemical Engineering',
        'Civil Engineering',
        'Computer Science and Information Technology',
        'Construction and Building Technology',
        'Cybersecurity and Computer Networking',
        'Data Science and Business Analytics',
        'Dentistry and Dental Sciences',
        'Economics',
        'Education and Teaching',
        'Early Childhood Education',
        'Electrical and Electronics Engineering',
        'Energy and Renewable Energy Engineering',
        'Environmental Science and Management',
        'Food Science and Nutrition',
        'Graphic Design and Multimedia',
        'Health Sciences and Healthcare Management',
        'Hospitality and Tourism Management',
        'Human Resource Management',
        'Industrial and Manufacturing Engineering',
        'International Business and Trade',
        'International Relations and Development Studies',
        'Journalism and Mass Communication',
        'Law and Legal Studies',
        'Logistics and Supply Chain Management',
        'Marketing and Digital Marketing',
        'Mathematics and Statistics',
        'Mechanical Engineering',
        'Medicine and Medical Sciences',
        'Mining and Geological Engineering',
        'Nursing and Midwifery',
        'Occupational Health and Safety',
        'Oil and Gas Engineering',
        'Pharmacy and Pharmaceutical Sciences',
        'Philosophy and Religious Studies',
        'Physics and Applied Physics',
        'Political Science and Governance',
        'Psychology and Mental Health',
        'Public Health',
        'Social Work and Community Development',
        'Software Engineering and Development',
        'Telecommunications Engineering',
        'Natural and Applied Sciences',
        'Languages and Literature',
        'Arts and Humanities',
        'Technical and Vocational Training',
        'Culinary Arts and Food Services',
        'Transportation and Maritime Studies',
        'Veterinary Medicine and Animal Sciences',
        'Sports and Recreation Management',
        'Security and Criminal Justice',
        'Other – Please Specify',
    ];
}

/** @return list<string> */
function pcvc_self_reg_education_levels(): array
{
    return [
        'Primary School',
        'Secondary / High School',
        'Certificate / Diploma',
        'College / AEC / DEC / DEP',
        "Bachelor's Degree",
        'Postgraduate Certificate / Diploma',
        "Master's Degree",
        'PhD / Doctorate',
        'Other',
    ];
}

/** @return list<string> */
function pcvc_self_reg_languages(): array
{
    return ['English', 'French', 'Either English or French'];
}

/** @return list<string> */
function pcvc_self_reg_sponsors(): array
{
    return [
        'Self-sponsored',
        'Father / Mother',
        'Husband / Wife',
        'Brother / Sister',
        'Other family member',
        'Company / Employer',
    ];
}

/**
 * Document slots. payment_proof is mandatory before submit.
 *
 * @return array<string, array{label:string,required:bool,accept:string}>
 */
function pcvc_self_reg_document_slots(): array
{
    return [
        'masters_certificate' => [
            'label' => '1. Master’s Certificate',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'masters_transcripts' => [
            'label' => '2. Master’s Academic Transcripts',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'bachelors_degree' => [
            'label' => '3. Bachelor’s Degree',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'transcripts' => [
            'label' => '4. Bachelor’s Degree Transcripts',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'diplomas' => [
            'label' => '5. Secondary School Diploma (A2)',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'secondary_school_reports' => [
            'label' => '6. Secondary School Reports',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'advanced_level_certificates' => [
            'label' => '7. Advanced Level Certificates',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'cv' => [
            'label' => '8. Updated Curriculum Vitae (CV)',
            'required' => false,
            'accept' => '.pdf,.doc,.docx,.jpg,.jpeg,.png',
        ],
        'passport' => [
            'label' => '9. Valid Passport',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'birth_certificate' => [
            'label' => '10. Birth Certificate',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'personal_statement' => [
            'label' => '11. Statement of Purpose (SOP) / Personal Statement',
            'required' => false,
            'accept' => '.pdf,.doc,.docx,.jpg,.jpeg,.png',
        ],
        'recommendation_letters' => [
            'label' => '12. Letters of Recommendation (if required)',
            'required' => false,
            'accept' => '.pdf,.doc,.docx,.jpg,.jpeg,.png',
        ],
        'language_certificate' => [
            'label' => '13. English Language Proficiency Certificate (if required)',
            'required' => false,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
        'payment_proof' => [
            'label' => '14. Proof of Application Fee Payment (if applicable)',
            'required' => true,
            'accept' => '.pdf,.jpg,.jpeg,.png,.webp',
        ],
    ];
}

function pcvc_self_reg_issue_link(
    mysqli $conn,
    ?int $adminId = null,
    string $source = 'link',
    ?int $referredByAdminId = null,
    string $referringAgentName = ''
): array {
    pcvc_self_reg_ensure_schema($conn);
    $source = in_array($source, ['link', 'manual'], true) ? $source : 'link';
    $token = bin2hex(random_bytes(32));
    $refId = ($referredByAdminId !== null && $referredByAdminId > 0) ? $referredByAdminId : null;
    $refName = mb_substr(trim($referringAgentName), 0, 200);
    if ($refName === '' && $refId !== null) {
        $refName = pcvc_self_reg_admin_label($conn, $refId);
    }
    $createdBy = ($adminId !== null && $adminId > 0) ? $adminId : null;
    $assignedTo = $refId; // auto-route referrals to the issuing account for follow-up

    if ($refId !== null) {
        $stmt = $conn->prepare(
            'INSERT INTO self_registrations
                (token, source, followup_status, created_by_admin_id, referred_by_admin_id,
                 assigned_to_admin_id, assigned_at, referring_agent)
             VALUES (?, ?, \'assigned\', ?, ?, ?, NOW(), ?)'
        );
        if (!$stmt) {
            throw new RuntimeException('Could not prepare self-registration insert: ' . $conn->error);
        }
        $stmt->bind_param('ssiiis', $token, $source, $createdBy, $refId, $assignedTo, $refName);
    } else {
        $stmt = $conn->prepare(
            'INSERT INTO self_registrations
                (token, source, followup_status, created_by_admin_id, referring_agent)
             VALUES (?, ?, \'new\', ?, ?)'
        );
        if (!$stmt) {
            throw new RuntimeException('Could not prepare self-registration insert: ' . $conn->error);
        }
        $stmt->bind_param('ssis', $token, $source, $createdBy, $refName);
    }

    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Could not create self-registration: ' . $err);
    }
    $id = (int) $stmt->insert_id;
    $stmt->close();

    return ['id' => $id, 'token' => $token, 'source' => $source];
}

function pcvc_self_reg_find_by_token(mysqli $conn, string $token): ?array
{
    pcvc_self_reg_ensure_schema($conn);
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = $conn->prepare('SELECT * FROM self_registrations WHERE token = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** @return array<string, array> keyed by doc_key */
function pcvc_self_reg_documents_map(mysqli $conn, int $registrationId): array
{
    $out = [];
    $stmt = $conn->prepare(
        'SELECT * FROM self_registration_documents WHERE registration_id = ?'
    );
    if (!$stmt) {
        return $out;
    }
    $stmt->bind_param('i', $registrationId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $out[(string) $row['doc_key']] = $row;
    }
    $stmt->close();
    return $out;
}

function pcvc_self_reg_base_url(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    return "{$scheme}://{$host}{$basePath}";
}

/** Fixed public link students always receive (no random token). */
function pcvc_self_reg_fixed_public_url(): string
{
    return pcvc_self_reg_base_url() . '/self-registration.php';
}

/** Tokenized URL for a specific draft/application (admin/manual use). */
function pcvc_self_reg_public_url(string $token): string
{
    return pcvc_self_reg_fixed_public_url() . '?token=' . rawurlencode($token);
}

/**
 * @return list<array>
 */
function pcvc_self_reg_recent(mysqli $conn, int $limit = 40): array
{
    return pcvc_self_reg_list_applications($conn, null, 'all', $limit);
}

/** @return array<string, string> */
function pcvc_self_reg_writable_fields(): array
{
    return [
        'full_name' => 'string',
        'date_of_birth' => 'date',
        'nationality' => 'string',
        'country_of_residence' => 'string',
        'destination_country' => 'string',
        'whatsapp' => 'string',
        'email' => 'string',
        'preferred_level' => 'string',
        'field_choice_1' => 'string',
        'field_choice_2' => 'string',
        'field_choice_3' => 'string',
        'field_choice_4' => 'string',
        'field_choice_5' => 'string',
        'other_field_specify' => 'string',
        'highest_education' => 'string',
        'previous_field' => 'string',
        'graduation_year' => 'string',
        'final_grade' => 'string',
        'preferred_language' => 'string',
        'preferred_intake' => 'string',
        'preferred_institution' => 'string',
        'preferred_province' => 'string',
        'sponsor' => 'string',
        'ready_to_pay' => 'yesno',
        'visa_refused' => 'yesno',
        'travel_with_family' => 'yesno',
        'referring_agent' => 'string',
        'declaration_accepted' => 'bool',
    ];
}

function pcvc_self_reg_sanitize_value(string $type, $raw): string
{
    $val = is_string($raw) ? trim($raw) : (is_scalar($raw) ? trim((string) $raw) : '');
    if ($type === 'date') {
        if ($val === '') {
            return '';
        }
        $dt = DateTime::createFromFormat('Y-m-d', $val);
        return ($dt && $dt->format('Y-m-d') === $val) ? $val : '';
    }
    if ($type === 'yesno') {
        return in_array($val, ['Yes', 'No'], true) ? $val : '';
    }
    if ($type === 'bool') {
        return ($val === '1' || $val === 'true' || $val === 'on' || $val === 'yes') ? '1' : '0';
    }
    return mb_substr($val, 0, 255);
}

/**
 * Find an existing submitted self-registration by email (case-insensitive).
 */
function pcvc_self_reg_find_submitted_by_email(mysqli $conn, string $email, int $excludeId = 0): ?array
{
    $norm = strtolower(trim($email));
    if ($norm === '') {
        return null;
    }
    $sql = "SELECT id, full_name, email, destination_country, preferred_intake, created_at
            FROM self_registrations
            WHERE status = 'submitted' AND LOWER(TRIM(email)) = ?"
        . ($excludeId > 0 ? ' AND id <> ?' : '')
        . ' ORDER BY id DESC LIMIT 1';
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    if ($excludeId > 0) {
        $stmt->bind_param('si', $norm, $excludeId);
    } else {
        $stmt->bind_param('s', $norm);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/**
 * List all submitted self-registrations sharing the same email.
 *
 * @return array<int,array<string,mixed>>
 */
function pcvc_self_reg_list_by_email(mysqli $conn, string $email): array
{
    $norm = strtolower(trim($email));
    if ($norm === '') {
        return [];
    }
    $stmt = $conn->prepare(
        "SELECT id, token, full_name, email, destination_country, preferred_intake, followup_status, source, created_at
         FROM self_registrations
         WHERE status = 'submitted' AND LOWER(TRIM(email)) = ?
         ORDER BY id DESC"
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('s', $norm);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Fetch uploaded doc_keys grouped by registration_id in one query.
 *
 * @param array<int,int> $regIds
 * @return array<int,array<string,bool>>
 */
function pcvc_self_reg_docs_by_reg_ids(mysqli $conn, array $regIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $regIds), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        return [];
    }
    $in = implode(',', $ids);
    $res = @$conn->query("SELECT registration_id, doc_key FROM self_registration_documents WHERE registration_id IN ({$in})");
    if (!$res) {
        return [];
    }
    $map = [];
    while ($row = $res->fetch_assoc()) {
        $rid = (int) ($row['registration_id'] ?? 0);
        $dk = (string) ($row['doc_key'] ?? '');
        if ($rid > 0 && $dk !== '') {
            $map[$rid][$dk] = true;
        }
    }
    $res->free();
    return $map;
}

/**
 * Create a new pre-filled draft self-registration linked to an existing student's email,
 * allowing staff to add another application under that existing email without triggering
 * the public duplicate-email block.
 *
 * @return array{id:int,token:string,url:string}
 */
function pcvc_self_reg_issue_additional_for_existing(mysqli $conn, int $existingId, int $adminId): array
{
    pcvc_self_reg_ensure_schema($conn);
    $existing = pcvc_self_reg_find_by_id($conn, $existingId);
    if (!$existing) {
        throw new InvalidArgumentException('Existing application not found.');
    }
    $token = bin2hex(random_bytes(32));
    $source = 'additional';
    $fullName = (string) ($existing['full_name'] ?? '');
    $dob = !empty($existing['date_of_birth']) ? (string) $existing['date_of_birth'] : null;
    $nationality = (string) ($existing['nationality'] ?? '');
    $residence = (string) ($existing['country_of_residence'] ?? '');
    $whatsapp = (string) ($existing['whatsapp'] ?? '');
    $email = (string) ($existing['email'] ?? '');
    $highestEd = (string) ($existing['highest_education'] ?? '');
    $prevField = (string) ($existing['previous_field'] ?? '');
    $gradYear = (string) ($existing['graduation_year'] ?? '');
    $finalGrade = (string) ($existing['final_grade'] ?? '');
    $prefLang = (string) ($existing['preferred_language'] ?? '');
    $sponsor = (string) ($existing['sponsor'] ?? '');
    $refAgent = (string) ($existing['referring_agent'] ?? '');
    $refAdminId = !empty($existing['referred_by_admin_id']) ? (int) $existing['referred_by_admin_id'] : ($adminId > 0 ? $adminId : null);
    $assignedId = !empty($existing['assigned_to_admin_id']) ? (int) $existing['assigned_to_admin_id'] : ($adminId > 0 ? $adminId : null);

    $stmt = $conn->prepare(
        "INSERT INTO self_registrations (
            token, status, source, parent_registration_id,
            full_name, date_of_birth, nationality, country_of_residence,
            whatsapp, email, highest_education, previous_field,
            graduation_year, final_grade, preferred_language, sponsor,
            referring_agent, referred_by_admin_id, assigned_to_admin_id, created_by_admin_id
        ) VALUES (
            ?, 'draft', ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?
        )"
    );
    if (!$stmt) {
        throw new RuntimeException('Could not prepare additional application: ' . $conn->error);
    }
    $stmt->bind_param(
        'ssisssssssssssssiii',
        $token,
        $source,
        $existingId,
        $fullName,
        $dob,
        $nationality,
        $residence,
        $whatsapp,
        $email,
        $highestEd,
        $prevField,
        $gradYear,
        $finalGrade,
        $prefLang,
        $sponsor,
        $refAgent,
        $refAdminId,
        $assignedId,
        $adminId
    );
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Could not create additional application: ' . $err);
    }
    $newId = (int) $conn->insert_id;
    $stmt->close();

    return [
        'id' => $newId,
        'token' => $token,
        'url' => pcvc_self_reg_public_url($token),
    ];
}
