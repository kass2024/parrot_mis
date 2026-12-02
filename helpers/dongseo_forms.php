<?php
declare(strict_types=1);

/**
 * Dongseo University applications (Korean Language + Graduate), Rotman-style flow:
 * public HTML form → pending queue → approve/reject → email filled PDF with chosen recipients.
 */

require_once __DIR__ . '/dongseo_layouts.php';

const DONGSEO_APPROVAL_CC = 'infos@visaconsultantcanada.com';

/** @return array{key:string,title:string,short:string,table:string,prefix:string,script:string,admin:string,assets:string,default_to:list<string>,to_options:array<string,string>} */
function dongseo_program(string $key): array
{
    $key = strtolower(trim($key));
    $programs = [
        'language' => [
            'key' => 'language',
            'title' => 'Application Form for Korean Language Program',
            'short' => 'Korean Language Program',
            'table' => 'korea_language_applications',
            'prefix' => 'KLP',
            'script' => 'korea-language-application.php',
            'admin' => 'korea-language-applications.php',
            'assets' => 'korea-language',
            'default_to' => ['ukipi2023@gmail.com'],
            'to_options' => [
                'ukipi2023@gmail.com' => 'ukipi2023@gmail.com',
                'infos@visaconsultantcanada.com' => 'infos@visaconsultantcanada.com',
            ],
        ],
        'graduate' => [
            'key' => 'graduate',
            'title' => 'Application Form for Graduate International Students',
            'short' => 'Graduate Program',
            'table' => 'korea_graduate_applications',
            'prefix' => 'KGP',
            'script' => 'korea-graduate-application.php',
            'admin' => 'korea-graduate-applications.php',
            'assets' => 'korea-graduate',
            'default_to' => ['ukipi2023@gmail.com'],
            'to_options' => [
                'ukipi2023@gmail.com' => 'ukipi2023@gmail.com',
                'infos@visaconsultantcanada.com' => 'infos@visaconsultantcanada.com',
            ],
        ],
    ];
    if (!isset($programs[$key])) {
        throw new InvalidArgumentException('Unknown Dongseo program.');
    }

    return $programs[$key];
}

function dongseo_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function dongseo_ensure_schema(mysqli $conn, string $programKey): void
{
    $p = dongseo_program($programKey);
    $table = $p['table'];
    $conn->query(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            reference_id CHAR(19) NOT NULL,
            given_name VARCHAR(200) NOT NULL,
            surname VARCHAR(200) NOT NULL,
            email VARCHAR(254) NOT NULL,
            form_data JSON NOT NULL,
            status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
            reviewed_by INT DEFAULT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            emailed_at DATETIME DEFAULT NULL,
            email_attempted_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_{$table}_ref (reference_id),
            KEY idx_{$table}_status (status, created_at)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function dongseo_recipients_path(string $programKey): string
{
    return dirname(__DIR__) . '/logs/dongseo_' . $programKey . '_mail_recipients.json';
}

function dongseo_approval_cc_email(): string
{
    return DONGSEO_APPROVAL_CC;
}

/** @return list<string> */
function dongseo_normalize_recipients(string $programKey, $raw): array
{
    $allowed = array_keys(dongseo_program($programKey)['to_options']);
    $default = dongseo_program($programKey)['default_to'];
    $picked = [];
    if (is_string($raw)) {
        $raw = [$raw];
    }
    if (!is_array($raw)) {
        return $default;
    }
    foreach ($raw as $email) {
        if (!is_string($email)) {
            continue;
        }
        $email = strtolower(trim($email));
        if (in_array($email, $allowed, true) && !in_array($email, $picked, true)) {
            $picked[] = $email;
        }
    }

    return $picked !== [] ? $picked : $default;
}

/** @return list<string> */
function dongseo_load_recipient_prefs(string $programKey): array
{
    $path = dongseo_recipients_path($programKey);
    if (!is_file($path)) {
        return dongseo_program($programKey)['default_to'];
    }
    $json = json_decode((string) file_get_contents($path), true);

    return dongseo_normalize_recipients($programKey, is_array($json) ? ($json['to'] ?? []) : []);
}

/** @param list<string> $recipients */
function dongseo_save_recipient_prefs(string $programKey, array $recipients): void
{
    $path = dongseo_recipients_path($programKey);
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    file_put_contents(
        $path,
        json_encode([
            'to' => dongseo_normalize_recipients($programKey, $recipients),
            'cc' => dongseo_approval_cc_email(),
        ], JSON_PRETTY_PRINT),
        LOCK_EX
    );
}

function dongseo_public_form_url(string $programKey): string
{
    $script = dongseo_program($programKey)['script'];
    if (is_file(__DIR__ . '/../includes/company_branding.php')) {
        require_once __DIR__ . '/../includes/company_branding.php';
        if (function_exists('pcvc_public_base_url')) {
            return rtrim(pcvc_public_base_url(), '/') . '/' . $script;
        }
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

    return $scheme . '://' . $host . $dir . '/' . $script;
}

/**
 * Field map: name => [label, type, maxlength]
 *
 * @return array<string, array{0:string,1:string,2?:int}>
 */
function dongseo_field_map(string $programKey): array
{
    $common = [
        'year_applying' => ['Year applying for', 'text', 10],
        'en_last' => ['English last / family name', 'text', 80],
        'en_first' => ['English first name', 'text', 80],
        'en_middle' => ['English middle name', 'text', 80],
        'native_last' => ['First-language last / family name', 'text', 80],
        'native_first' => ['First-language first name', 'text', 80],
        'native_middle' => ['First-language middle name', 'text', 80],
        'birth_date' => ['Date of birth', 'text', 40],
        'passport' => ['Passport number', 'text', 60],
        'nationality' => ['Nationality', 'text', 80],
        'mailing_address' => ['Mailing address', 'text', 250],
        'zip_code' => ['Zip / postal code', 'text', 30],
        'home_phone' => ['Area code & phone number', 'tel', 40],
        'cellular' => ['Cellular phone', 'tel', 40],
        'email' => ['E-mail address', 'email', 120],
        'korea_phone' => ['Contact phone in Korea (if any)', 'tel', 40],
        'korean_level' => ['Korean proficiency test level (if any)', 'text', 40],
        'first_language' => ['First language', 'text', 60],
        'guardian_other' => ['Guardian relationship (if Other)', 'text', 60],
        'guardian_name' => ['Guardian full name', 'text', 120],
        'guardian_nationality' => ['Guardian nationality', 'text', 80],
        'guardian_birth' => ['Guardian date of birth', 'text', 40],
        'guardian_address' => ['Guardian mailing address', 'text', 250],
        'guardian_phone' => ['Guardian phone number', 'tel', 40],
        'study_from' => ['Period of study — from (DD/MM/YYYY)', 'text', 40],
        'study_to' => ['Period of study — to (DD/MM/YYYY)', 'text', 40],
        'personal_statement' => ['Personal statement (250–500 words)', 'textarea', 4000],
        'study_plan' => ['Study plan at DSU', 'textarea', 4000],
        'signature_name' => ['Applicant signature (full name)', 'text', 120],
        'signature_date' => ['Signature date', 'text', 40],
        'fin_en_last' => ['Financial affidavit — applicant English last name', 'text', 80],
        'fin_en_first' => ['Financial affidavit — applicant English first name', 'text', 80],
        'fin_en_middle' => ['Financial affidavit — applicant English middle name', 'text', 80],
        'fin_native_last' => ['Financial affidavit — applicant native last name', 'text', 80],
        'fin_native_first' => ['Financial affidavit — applicant native first name', 'text', 80],
        'fin_birth' => ['Financial affidavit — applicant date of birth', 'text', 40],
        'fin_school' => ['School currently attending', 'text', 160],
        'fin_grad_date' => ['Date of graduation / expected', 'text', 40],
        'sponsor_en_last' => ['Sponsor English last name', 'text', 80],
        'sponsor_en_first' => ['Sponsor English first name', 'text', 80],
        'sponsor_en_middle' => ['Sponsor English middle name', 'text', 80],
        'sponsor_native_last' => ['Sponsor native last name', 'text', 80],
        'sponsor_native_first' => ['Sponsor native first name', 'text', 80],
        'sponsor_relation' => ['Sponsor relationship to applicant', 'text', 80],
        'sponsor_occupation' => ['Sponsor occupation', 'text', 120],
        'sponsor_address' => ['Sponsor mailing address', 'text', 250],
        'sponsor_zip' => ['Sponsor zip code', 'text', 30],
        'sponsor_phone' => ['Sponsor phone', 'tel', 40],
        'sponsor_cellular' => ['Sponsor cellular', 'tel', 40],
        'sponsor_signature' => ['Sponsor signature (full name)', 'text', 120],
        'sponsor_date' => ['Sponsor signature date', 'text', 40],
        'med_name' => ['Medical form — name', 'text', 120],
        'med_birth' => ['Medical form — date of birth', 'text', 40],
        'med_nationality' => ['Medical form — nationality', 'text', 80],
        'med_notes' => ['Medical notes / suggestions', 'textarea', 2000],
        'med_physician' => ['Physician signature / name', 'text', 120],
        'med_date' => ['Medical form date', 'text', 40],
    ];
    for ($i = 1; $i <= 3; $i++) {
        $common["sec{$i}_name"] = ["Secondary school {$i} — institution", 'text', 160];
        $common["sec{$i}_from"] = ["Secondary school {$i} — attendance from", 'text', 40];
        $common["sec{$i}_to"] = ["Secondary school {$i} — attendance to", 'text', 40];
        $common["sec{$i}_address"] = ["Secondary school {$i} — address & country", 'text', 200];
        $common["sec{$i}_degree"] = ["Secondary school {$i} — degree date", 'text', 40];
        $common["sec{$i}_phone"] = ["Secondary school {$i} — telephone", 'tel', 40];
        $common["sec{$i}_fax"] = ["Secondary school {$i} — fax", 'text', 40];
        $common["ps{$i}_name"] = ["Post-secondary {$i} — institution", 'text', 160];
        $common["ps{$i}_from"] = ["Post-secondary {$i} — attendance from", 'text', 40];
        $common["ps{$i}_to"] = ["Post-secondary {$i} — attendance to", 'text', 40];
        $common["ps{$i}_address"] = ["Post-secondary {$i} — address & country", 'text', 200];
        $common["ps{$i}_degree"] = ["Post-secondary {$i} — degree date", 'text', 40];
        $common["ps{$i}_phone"] = ["Post-secondary {$i} — telephone", 'tel', 40];
        $common["ps{$i}_fax"] = ["Post-secondary {$i} — fax", 'text', 40];
        $common["ps{$i}_gpa"] = ["Post-secondary {$i} — GPA (out of)", 'text', 40];
        $common["ps{$i}_converted"] = ["Post-secondary {$i} — converted score /100", 'text', 20];
    }
    if ($programKey === 'graduate') {
        $common['degree_other'] = ['Other degree (describe)', 'text', 120];
        $common['grad_school'] = ['Graduate school name', 'text', 160];
        $common['grad_major'] = ['Major', 'text', 120];
        $common['eval_student_name'] = ['Professor evaluation — student name', 'text', 160];
        $common['eval_student_address'] = ['Professor evaluation — student address', 'text', 250];
        $common['eval_student_school'] = ['Professor evaluation — school currently attended', 'text', 160];
        $common['eval_student_birth'] = ['Professor evaluation — student date of birth', 'text', 40];
        $common['eval_student_gender'] = ['Professor evaluation — gender', 'text', 40];
        $common['prof_name'] = ['Professor name', 'text', 120];
        $common['prof_school'] = ['Professor school', 'text', 160];
        $common['prof_department'] = ['Professor department', 'text', 120];
        $common['prof_major'] = ['Professor major', 'text', 120];
        $common['prof_address'] = ['Professor school address', 'text', 250];
        $common['prof_phone'] = ['Professor phone', 'tel', 40];
        $common['prof_fax'] = ['Professor fax', 'text', 40];
        $common['prof_email'] = ['Professor email', 'email', 120];
        $common['prof_known'] = ['How long / in what context known', 'textarea', 800];
        $common['prof_courses'] = ['Courses taught to student', 'textarea', 800];
        $common['prof_comments'] = ['Professor evaluation comments', 'textarea', 3000];
        $common['prof_signature'] = ['Professor signature', 'text', 120];
        $common['prof_date'] = ['Professor signature date', 'text', 40];
    }

    return $common;
}

/** @return array<string, array<string,string>> */
function dongseo_choice_map(string $programKey): array
{
    $map = [
        'semester' => [
            'fall' => 'Fall Semester (September)',
            'spring' => 'Spring Semester (March)',
        ],
        'sex' => ['female' => 'Female', 'male' => 'Male'],
        'guardian_rel' => ['father' => 'Father', 'mother' => 'Mother', 'other' => 'Other'],
        'program_category' => ['korean_language' => 'Korean Language Program'],
        'dormitory' => [
            'yes' => 'Yes — campus dormitory',
            'no' => 'No — I will find my own accommodation',
        ],
        'fin_sex' => ['female' => 'Female', 'male' => 'Male'],
        'sponsor_sex' => ['female' => 'Female', 'male' => 'Male'],
        'med_sex' => ['female' => 'Female', 'male' => 'Male'],
        'tdp_history' => ['yes' => 'Yes', 'no' => 'No', 'unknown' => 'Unknown'],
        'mmr_history' => ['yes' => 'Yes', 'no' => 'No', 'unknown' => 'Unknown'],
    ];
    if ($programKey === 'graduate') {
        $map['marital'] = ['single' => 'Single', 'married' => 'Married'];
        $map['degree_type'] = ['ma' => 'MA', 'doctoral' => 'Doctoral', 'other' => 'Other'];
        unset($map['program_category']);
    }

    return $map;
}

/**
 * @return list<array{title:string,hint?:string,fields:list<string>,choices:list<string>}>
 */
function dongseo_sections(string $programKey): array
{
    $eduSec = [];
    $eduPs = [];
    for ($i = 1; $i <= 3; $i++) {
        $eduSec = array_merge($eduSec, [
            "sec{$i}_name", "sec{$i}_from", "sec{$i}_to", "sec{$i}_address", "sec{$i}_degree", "sec{$i}_phone", "sec{$i}_fax",
        ]);
        $ps = ["ps{$i}_name", "ps{$i}_from", "ps{$i}_to", "ps{$i}_address", "ps{$i}_degree", "ps{$i}_phone", "ps{$i}_fax"];
        if ($programKey === 'graduate') {
            $ps[] = "ps{$i}_gpa";
            $ps[] = "ps{$i}_converted";
        }
        $eduPs = array_merge($eduPs, $ps);
    }

    $sections = [
        [
            'title' => 'Semester applying for',
            'hint' => 'Dongseo University — International Exchange Center. Deadlines: Fall (May 31), Spring (November 30).',
            'fields' => ['year_applying'],
            'choices' => ['semester'],
        ],
        [
            'title' => 'Personal information',
            'hint' => 'Complete in English' . ($programKey === 'graduate' ? ', Japanese, or Korean.' : ' or Korean.'),
            'fields' => [
                'en_last', 'en_first', 'en_middle', 'native_last', 'native_first', 'native_middle',
                'birth_date', 'passport', 'nationality', 'mailing_address', 'zip_code', 'home_phone',
                'cellular', 'email', 'korea_phone', 'korean_level', 'first_language',
            ],
            'choices' => $programKey === 'graduate'
                ? ['sex', 'marital']
                : ['sex'],
        ],
        [
            'title' => 'Emergency contact (guardian)',
            'fields' => [
                'guardian_other', 'guardian_name', 'guardian_nationality', 'guardian_birth',
                'guardian_address', 'guardian_phone',
            ],
            'choices' => ['guardian_rel'],
        ],
    ];

    if ($programKey === 'language') {
        $sections[] = [
            'title' => 'Academic programs',
            'fields' => ['study_from', 'study_to'],
            'choices' => ['program_category'],
        ];
    } else {
        $sections[] = [
            'title' => 'Academic programs',
            'fields' => ['degree_other', 'grad_school', 'grad_major'],
            'choices' => ['degree_type'],
        ];
    }

    $sections[] = [
        'title' => 'Educational history — secondary (middle & high school)',
        'hint' => 'List institutions beginning with the first year of secondary school. Do not abbreviate.',
        'fields' => $eduSec,
        'choices' => [],
    ];
    $sections[] = [
        'title' => 'Educational history — post-secondary',
        'hint' => $programKey === 'graduate'
            ? 'GPA and converted scores are required for graduate applications.'
            : 'Include undergraduate and graduate studies if any.',
        'fields' => $eduPs,
        'choices' => [],
    ];
    $sections[] = [
        'title' => 'On-campus housing',
        'fields' => [],
        'choices' => ['dormitory'],
    ];
    $sections[] = [
        'title' => 'Personal statement',
        'hint' => 'Write 250–500 words so we may understand you better. You may attach a separate essay if needed; paste the text here for online review.',
        'fields' => ['personal_statement', 'signature_name', 'signature_date'],
        'choices' => [],
    ];

    if ($programKey === 'graduate') {
        $sections[] = [
            'title' => 'Professor evaluation (applicant portion)',
            'hint' => 'Fill student details, then ask a professor to complete the remainder.',
            'fields' => [
                'eval_student_name', 'eval_student_birth', 'eval_student_gender',
                'eval_student_address', 'eval_student_school',
            ],
            'choices' => [],
        ];
        $sections[] = [
            'title' => 'Professor evaluation (professor portion)',
            'fields' => [
                'prof_name', 'prof_school', 'prof_department', 'prof_major', 'prof_address',
                'prof_phone', 'prof_fax', 'prof_email', 'prof_known', 'prof_courses',
                'prof_comments', 'prof_signature', 'prof_date',
            ],
            'choices' => [],
        ];
        $sections[] = [
            'title' => 'Study plan',
            'hint' => 'State your further academic plans at Dongseo University.',
            'fields' => ['study_plan'],
            'choices' => [],
        ];
    }

    $sections[] = [
        'title' => 'Financial affidavit — applicant',
        'fields' => [
            'fin_en_last', 'fin_en_first', 'fin_en_middle', 'fin_native_last', 'fin_native_first',
            'fin_birth', 'fin_school', 'fin_grad_date',
        ],
        'choices' => ['fin_sex'],
    ];
    $sections[] = [
        'title' => 'Financial affidavit — sponsor',
        'hint' => 'Sponsor certifies full financial responsibility for education and living expenses.',
        'fields' => [
            'sponsor_en_last', 'sponsor_en_first', 'sponsor_en_middle',
            'sponsor_native_last', 'sponsor_native_first', 'sponsor_relation', 'sponsor_occupation',
            'sponsor_address', 'sponsor_zip', 'sponsor_phone', 'sponsor_cellular',
            'sponsor_signature', 'sponsor_date',
        ],
        'choices' => ['sponsor_sex'],
    ];
    $sections[] = [
        'title' => 'Medical check-up report',
        'hint' => 'TDP and MMR are mandatory before coming to DSU. A hospital form may replace this if it contains the same information.',
        'fields' => ['med_name', 'med_birth', 'med_nationality', 'med_notes', 'med_physician', 'med_date'],
        'choices' => ['med_sex', 'tdp_history', 'mmr_history'],
    ];

    return $sections;
}

/** @return list<string> */
function dongseo_required_fields(string $programKey): array
{
    return ['en_last', 'en_first', 'email', 'birth_date', 'nationality', 'cellular', 'signature_name', 'signature_date'];
}

/**
 * @param array<string,mixed> $input
 * @param list<string> $errors
 * @return array<string,string>
 */
function dongseo_collect_fields(string $programKey, array $input, array &$errors): array
{
    $fields = dongseo_field_map($programKey);
    $choices = dongseo_choice_map($programKey);
    $out = [];
    foreach ($fields as $name => [$label, $type, $max]) {
        $raw = isset($input[$name]) ? trim((string) $input[$name]) : '';
        if (mb_strlen($raw) > $max) {
            $raw = mb_substr($raw, 0, $max);
        }
        if ($type === 'email' && $raw !== '' && !filter_var($raw, FILTER_VALIDATE_EMAIL)) {
            $errors[] = $label . ' must be a valid email.';
        }
        $out[$name] = $raw;
    }
    foreach ($choices as $name => $options) {
        $raw = isset($input[$name]) ? trim((string) $input[$name]) : '';
        if ($raw !== '' && !isset($options[$raw])) {
            $errors[] = 'Invalid choice for ' . $name . '.';
            $raw = '';
        }
        $out[$name] = $raw;
    }
    foreach (dongseo_required_fields($programKey) as $req) {
        if (($out[$req] ?? '') === '') {
            $label = $fields[$req][0] ?? $req;
            $errors[] = $label . ' is required.';
        }
    }

    return $out;
}

function dongseo_application_by_id(mysqli $conn, string $programKey, int $id): ?array
{
    dongseo_ensure_schema($conn, $programKey);
    $table = dongseo_program($programKey)['table'];
    $stmt = $conn->prepare("SELECT * FROM `{$table}` WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    return $row;
}

function dongseo_photo_dir(string $programKey): string
{
    return dirname(__DIR__) . '/uploads/dongseo/' . $programKey;
}

/**
 * @param array<string,mixed> $file $_FILES entry
 * @param list<string> $errors
 */
function dongseo_store_photo(string $programKey, string $reference, array $file, array &$errors): ?string
{
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Passport photo (3×4 cm) is required.';
        return null;
    }
    if ($err !== UPLOAD_ERR_OK) {
        $errors[] = 'Photo upload failed. Please try again.';
        return null;
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp) || $size <= 0 || $size > 3 * 1024 * 1024) {
        $errors[] = 'Photo must be a JPG/PNG under 3 MB.';
        return null;
    }
    $info = @getimagesize($tmp);
    if ($info === false || !in_array((int) $info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        $errors[] = 'Photo must be a JPG, PNG, or WEBP image.';
        return null;
    }
    $ext = ((int) $info[2] === IMAGETYPE_PNG) ? 'png' : (((int) $info[2] === IMAGETYPE_WEBP) ? 'webp' : 'jpg');
    $dir = dongseo_photo_dir($programKey);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        $errors[] = 'Could not store the photo.';
        return null;
    }
    $safeRef = preg_replace('/[^A-Za-z0-9_-]/', '', $reference) ?: 'photo';
    $name = $safeRef . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    if (!move_uploaded_file($tmp, $dest)) {
        $errors[] = 'Could not save the photo.';
        return null;
    }
    @chmod($dest, 0644);

    return 'uploads/dongseo/' . $programKey . '/' . $name;
}

function dongseo_photo_absolute_path(string $relative): string
{
    $relative = str_replace('\\', '/', ltrim($relative, '/'));
    if ($relative === '' || str_contains($relative, '..')) {
        return '';
    }

    return dirname(__DIR__) . '/' . $relative;
}

/** @return list<string> */
function dongseo_layout_mapped_keys(string $programKey): array
{
    $keys = [];
    foreach (dongseo_form_pages($programKey) as $page) {
        foreach (array_keys($page['text'] ?? []) as $name) {
            $keys[$name] = true;
        }
        foreach (array_keys($page['areas'] ?? []) as $name) {
            $keys[$name] = true;
        }
        foreach (array_keys($page['choices'] ?? []) as $name) {
            $keys[$name] = true;
        }
    }

    return array_keys($keys);
}

/**
 * Fit an image inside a box (contain), centered. Returns [x, y, w, h] in PDF points.
 *
 * @return array{0:float,1:float,2:float,3:float}
 */
function dongseo_fit_photo_box(string $absPath, float $boxX, float $boxY, float $boxW, float $boxH): array
{
    $info = @getimagesize($absPath);
    if ($info === false || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
        return [$boxX, $boxY, $boxW, $boxH];
    }
    $scale = min($boxW / (float) $info[0], $boxH / (float) $info[1]);
    $w = (float) $info[0] * $scale;
    $h = (float) $info[1] * $scale;

    return [$boxX + ($boxW - $w) / 2.0, $boxY + ($boxH - $h) / 2.0, $w, $h];
}

/**
 * Split a date string into three parts for form slots (printed slashes stay on the template).
 * Two-part values (e.g. 11/17) map to first + third slots (MM/YY or DD/YYYY).
 *
 * @return array{0:string,1:string,2:string}
 */
function dongseo_date_parts(string $value): array
{
    $raw = trim($value);
    if ($raw === '') {
        return ['', '', ''];
    }
    $normalized = preg_replace('/[\s.\-]+/u', '/', $raw) ?? $raw;
    $parts = array_values(array_filter(
        explode('/', $normalized),
        static fn(string $p): bool => $p !== ''
    ));
    if (count($parts) === 1) {
        $digits = preg_replace('/\D+/', '', $parts[0]) ?? '';
        if (strlen($digits) === 8) {
            return [substr($digits, 0, 2), substr($digits, 2, 2), substr($digits, 4, 4)];
        }
        if (strlen($digits) === 6) {
            return [substr($digits, 0, 2), substr($digits, 2, 2), substr($digits, 4, 2)];
        }

        return [$parts[0], '', ''];
    }
    if (count($parts) === 2) {
        // MM/YY (or DD/YYYY) → first two printed slots; leave the third blank.
        return [$parts[0], $parts[1], ''];
    }

    return [
        (string) ($parts[0] ?? ''),
        (string) ($parts[1] ?? ''),
        (string) ($parts[2] ?? ''),
    ];
}

function dongseo_application_pdf(string $programKey, array $values): string
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $p = dongseo_program($programKey);
    $assets = dirname(__DIR__) . '/assets/' . $p['assets'];
    $pages = dongseo_form_pages($programKey);
    $root = dirname(__DIR__);
    $pdf = new Dompdf\Dompdf(new Dompdf\Options([
        'chroot' => $root,
        'isFontSubsettingEnabled' => true,
        'defaultFont' => 'DejaVu Sans',
    ]));
    $pdf->setPaper([0, 0, DONGSEO_PAGE_WIDTH, DONGSEO_PAGE_HEIGHT]);
    $canvas = $pdf->getCanvas();
    $metrics = $pdf->getFontMetrics();
    // Clean sans for filled answers — readable and professional on the printed form.
    $font = $metrics->getFont('DejaVu Sans');
    $ink = [0.05, 0.08, 0.14];
    // Dompdf CPDF::getFontHeight() matches FontMetrics::getFontBaseline(), NOT getFontHeight().
    // Canvas::text($x,$y) treats $y as glyph TOP; internal baseline = top + cpdfHeight.
    $cpdfHeight = static function (float $size) use ($metrics, $font): float {
        return max(1.0, $metrics->getFontBaseline($font, $size));
    };
    $textTop = static function (float $underlineY, float $size) use ($cpdfHeight): float {
        // Layout Y is writing-line mid/rule; keep a clear ~3pt air gap above the ink.
        return $underlineY - $cpdfHeight($size) - 4.0;
    };
    $first = true;
    $drawn = [];

    foreach ($pages as $number => $page) {
        $image = $assets . '/page-' . $number . '.jpg';
        if (!is_file($image)) {
            continue;
        }
        if (!$first) {
            $canvas->new_page();
        }
        $first = false;
        $canvas->image($image, 0, 0, DONGSEO_PAGE_WIDTH, DONGSEO_PAGE_HEIGHT);

        if (!empty($page['photo']) && is_array($page['photo'])) {
            $rel = trim((string) ($values['photo_path'] ?? ''));
            $abs = $rel !== '' ? dongseo_photo_absolute_path($rel) : '';
            if ($abs !== '' && is_file($abs)) {
                [$px, $py, $pw, $ph] = $page['photo'];
                // Inset slightly inside the printed 3×4cm frame, then contain-fit.
                $inset = 1.5;
                [$dx, $dy, $dw, $dh] = dongseo_fit_photo_box(
                    $abs,
                    (float) $px + $inset,
                    (float) $py + $inset,
                    max(10.0, (float) $pw - 2 * $inset),
                    max(10.0, (float) $ph - 2 * $inset)
                );
                $canvas->image($abs, $dx, $dy, $dw, $dh);
            }
        }

        foreach ($page['text'] as $name => $field) {
            $value = trim((string) ($values[$name] ?? ''));
            $drawn[$name] = true;
            if ($value === '') {
                continue;
            }
            $kind = (string) ($field[4] ?? '');
            // Slotted dates: template already prints / separators (att = MM/DD/YY, dmy = DD/MM/YYYY).
            if (($kind === 'att' || $kind === 'dmy') && isset($field[5], $field[6])) {
                [$p1, $p2, $p3] = dongseo_date_parts($value);
                $slots = [
                    [(float) $field[1], $p1],
                    [(float) $field[5], $p2],
                    [(float) $field[6], $p3],
                ];
                $size = $kind === 'att' ? 7.0 : 8.5;
                $yLine = (float) $field[2];
                // Slotted dates share the slash/underscore baseline (sit on the printed guides).
                $slotTop = $yLine - $cpdfHeight($size) - ($kind === 'dmy' ? 0.4 : 0.8);
                foreach ($slots as [$sx, $part]) {
                    if ($part === '') {
                        continue;
                    }
                    $canvas->text($sx, $slotTop, $part, $font, $size, $ink);
                }
                continue;
            }
            [, $x, $y, $width] = $field;
            $baseSize = str_contains($name, 'address') || str_contains($name, 'email') ? 8.0 : 9.0;
            if (str_starts_with($name, 'sec') || str_starts_with($name, 'ps')) {
                $baseSize = 7.5;
            }
            $widthAt = $metrics->getTextWidth($value, $font, $baseSize);
            $size = max(6.5, $baseSize * min(1.0, ((float) $width - 2) / max(1.0, $widthAt)));
            $canvas->text((float) $x + 1, $textTop((float) $y, $size), $value, $font, $size, $ink);
        }

        foreach ($page['areas'] ?? [] as $name => $area) {
            $value = trim((string) ($values[$name] ?? ''));
            $drawn[$name] = true;
            if ($value === '') {
                continue;
            }
            [, $x, $y, $width, $height] = $area;
            $areaSize = 8.5;
            $lines = preg_split('/\R/u', $value) ?: [$value];
            $wrapped = [];
            foreach ($lines as $line) {
                $words = preg_split('/\s+/u', $line) ?: [];
                $current = '';
                foreach ($words as $word) {
                    $trial = $current === '' ? $word : $current . ' ' . $word;
                    if ($metrics->getTextWidth($trial, $font, $areaSize) > ((float) $width - 4) && $current !== '') {
                        $wrapped[] = $current;
                        $current = $word;
                    } else {
                        $current = $trial;
                    }
                }
                $wrapped[] = $current;
            }
            // Area Y is the first ruled line / top writing guide inside the box.
            $lineH = $cpdfHeight($areaSize) + 3.5;
            $underline = (float) $y;
            $maxY = (float) $y + (float) $height - 4;
            foreach ($wrapped as $line) {
                if ($underline > $maxY) {
                    break;
                }
                $canvas->text((float) $x + 2, $textTop($underline, $areaSize), $line, $font, $areaSize, $ink);
                $underline += $lineH;
            }
        }

        foreach ($page['choices'] as $name => $options) {
            $drawn[$name] = true;
            foreach ($options as $value => [, $x, $y]) {
                if (($values[$name] ?? '') === $value) {
                    // SymbolMT empty-box glyph is tall (~6.6×13.5); tick in the visible square.
                    $cx = (float) $x + 3.6;
                    $cy = (float) $y + 10.2;
                    $canvas->line($cx - 1.9, $cy + 0.2, $cx - 0.2, $cy + 2.0, $ink, 1.25);
                    $canvas->line($cx - 0.2, $cy + 2.0, $cx + 2.4, $cy - 2.1, $ink, 1.25);
                }
            }
        }
    }

    if ($first) {
        throw new RuntimeException('Dongseo form page images are missing.');
    }

    // Ensure no filled HTML field is lost: appendix page for unmapped / overflow values.
    $fields = dongseo_field_map($programKey);
    $choices = dongseo_choice_map($programKey);
    $extra = [];
    foreach ($fields as $name => [$label]) {
        if (isset($drawn[$name])) {
            continue;
        }
        $val = trim((string) ($values[$name] ?? ''));
        if ($val !== '') {
            $extra[] = [$label, $val];
        }
    }
    foreach ($choices as $name => $options) {
        if (isset($drawn[$name])) {
            continue;
        }
        $val = (string) ($values[$name] ?? '');
        if ($val !== '') {
            $extra[] = [ucwords(str_replace('_', ' ', $name)), $options[$val] ?? $val];
        }
    }
    if ($extra !== []) {
        $canvas->new_page();
        $y = 40.0;
        $canvas->text(40, $y, 'Additional transferred answers', $font, 12, $ink);
        $y += 22;
        foreach ($extra as [$label, $val]) {
            $line = $label . ': ' . $val;
            $chunks = [];
            $words = preg_split('/\s+/u', $line) ?: [$line];
            $cur = '';
            foreach ($words as $w) {
                $trial = $cur === '' ? $w : $cur . ' ' . $w;
                if ($metrics->getTextWidth($trial, $font, 9) > 500 && $cur !== '') {
                    $chunks[] = $cur;
                    $cur = $w;
                } else {
                    $cur = $trial;
                }
            }
            $chunks[] = $cur;
            foreach ($chunks as $chunk) {
                if ($y > 800) {
                    $canvas->new_page();
                    $y = 40;
                }
                $canvas->text(40, $y, $chunk, $font, 9, $ink);
                $y += 13;
            }
            $y += 4;
        }
    }

    return $pdf->output();
}

function dongseo_send_submission_receipt(string $programKey, string $email, string $fullName, string $reference): bool
{
    require_once __DIR__ . '/mail_smtp.php';
    $p = dongseo_program($programKey);
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#16294b;line-height:1.55">'
        . '<p>Hello <strong>' . dongseo_html($fullName !== '' ? $fullName : 'Applicant') . '</strong>,</p>'
        . '<p>We received your <strong>' . dongseo_html($p['short']) . '</strong> application for Dongseo University.</p>'
        . '<p>Your reference number is <strong>' . dongseo_html($reference) . '</strong>.</p>'
        . '<p>Admissions will review your application. You will be contacted if more information is needed.</p>'
        . '<p style="color:#64748b;font-size:13px">Automated confirmation from Parrot Canada Visa Consultant.</p>'
        . '</div>';
    $result = sendSMTPMailDetailed($email, $p['short'] . ' application received — ' . $reference, $html);

    return !empty($result['ok']);
}

/**
 * @param list<string>|null $toEmails
 */
function dongseo_send_approved_application(string $programKey, array $application, ?array $toEmails = null): bool
{
    require_once __DIR__ . '/mail_smtp.php';
    $p = dongseo_program($programKey);
    $values = json_decode((string) $application['form_data'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($values)) {
        throw new RuntimeException('Invalid form data.');
    }
    $pdf = dongseo_application_pdf($programKey, $values);
    $temporary = tempnam(sys_get_temp_dir(), 'dongseo-');
    if ($temporary === false) {
        throw new RuntimeException('Could not create attachment.');
    }
    $attachment = $temporary . '.pdf';
    if (!rename($temporary, $attachment)) {
        @unlink($temporary);
        throw new RuntimeException('Could not name attachment.');
    }
    try {
        file_put_contents($attachment, $pdf);
        $recipients = dongseo_normalize_recipients($programKey, $toEmails ?? dongseo_load_recipient_prefs($programKey));
        $primary = $recipients[0];
        $extraTo = array_slice($recipients, 1);
        $cc = array_values(array_unique(array_merge($extraTo, [dongseo_approval_cc_email()])));
        $reference = (string) $application['reference_id'];
        $result = sendSMTPMailDetailed(
            $primary,
            'Approved ' . $p['short'] . ' application ' . $reference,
            '<p>The approved <strong>' . dongseo_html($p['short']) . '</strong> application '
                . dongseo_html($reference) . ' is attached.</p>'
                . '<p style="color:#64748b;font-size:13px">To: ' . dongseo_html(implode(', ', $recipients))
                . '<br>CC: ' . dongseo_html(dongseo_approval_cc_email()) . '</p>',
            [['path' => $attachment, 'name' => (str_starts_with($reference, $p['prefix'] . '-') ? $reference : $p['prefix'] . '-' . $reference) . '.pdf']],
            [],
            static function () {
                $mail = xander_create_phpmailer_applicant_sender();
                $mail->Timeout = 15;
                $mail->Timelimit = 20;
                return $mail;
            },
            $cc
        );

        return !empty($result['ok']);
    } finally {
        @unlink($attachment);
    }
}

function dongseo_review_application(
    mysqli $conn,
    string $programKey,
    int $id,
    int $reviewer,
    string $action,
    callable $send
): string {
    dongseo_ensure_schema($conn, $programKey);
    $table = dongseo_program($programKey)['table'];
    $lock = $conn->prepare("SELECT GET_LOCK(CONCAT(DATABASE(), ':dongseo:{$programKey}:', ?), 0)");
    $lock->bind_param('i', $id);
    $lock->execute();
    $got = (int) ($lock->get_result()->fetch_row()[0] ?? 0);
    $lock->close();
    if ($got !== 1) {
        return 'This application is being processed. Please refresh.';
    }
    try {
        $application = dongseo_application_by_id($conn, $programKey, $id);
        if ($application === null) {
            return 'Application not found.';
        }
        if ($action === 'reject') {
            $stmt = $conn->prepare("UPDATE `{$table}` SET status='rejected', reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
            $stmt->bind_param('ii', $reviewer, $id);
            $stmt->execute();
            $ok = $stmt->affected_rows === 1;
            $stmt->close();

            return $ok ? 'Application rejected.' : 'This application has already been reviewed.';
        }
        if ($action === 'approve' && $application['status'] === 'pending') {
            $stmt = $conn->prepare("UPDATE `{$table}` SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=?");
            $stmt->bind_param('ii', $reviewer, $id);
            $stmt->execute();
            $stmt->close();
            $application['status'] = 'approved';
        }
        if ($application['status'] !== 'approved') {
            return 'Only approved applications can be emailed.';
        }
        if ($application['emailed_at'] !== null) {
            return 'The approved application has already been emailed.';
        }
        $stmt = $conn->prepare("UPDATE `{$table}` SET email_attempted_at=NOW() WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        try {
            $sent = $send($application);
        } catch (Throwable $e) {
            error_log('Dongseo email failed for ' . $application['reference_id'] . ' (' . $e->getMessage() . ')');
            $sent = false;
        }
        if (!$sent) {
            return 'Application approved. Email could not be sent. Use Retry email.';
        }
        $stmt = $conn->prepare("UPDATE `{$table}` SET emailed_at=NOW() WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();

        return 'Application approved and emailed.';
    } finally {
        $unlock = $conn->prepare("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':dongseo:{$programKey}:', ?))");
        $unlock->bind_param('i', $id);
        $unlock->execute();
        $unlock->close();
    }
}
