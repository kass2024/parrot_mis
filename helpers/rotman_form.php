<?php
declare(strict_types=1);

const ROTMAN_PAGE_WIDTH = 595.32;
const ROTMAN_PAGE_HEIGHT = 842.04;
const ROTMAN_APPROVAL_EMAIL = 'ukipi2023@gmail.com';
const ROTMAN_APPROVAL_CC_EMAIL = 'infos@visaconsultantcanada.com';

/** Selectable TO recipients for approved PDF emails. */
function rotman_approval_to_options(): array
{
    return [
        'ukipi2023@gmail.com' => 'ukipi2023@gmail.com',
        'admission@rotmanschool.ca' => 'admission@rotmanschool.ca',
    ];
}

function rotman_approval_cc_email(): string
{
    return ROTMAN_APPROVAL_CC_EMAIL;
}

/**
 * @param mixed $raw
 * @return list<string>
 */
function rotman_normalize_approval_recipients($raw): array
{
    $allowed = array_keys(rotman_approval_to_options());
    $picked = [];
    if (is_string($raw)) {
        $raw = [$raw];
    }
    if (!is_array($raw)) {
        return [ROTMAN_APPROVAL_EMAIL];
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

    return $picked !== [] ? $picked : [ROTMAN_APPROVAL_EMAIL];
}

function rotman_recipients_prefs_path(): string
{
    return dirname(__DIR__) . '/logs/rotman_mail_recipients.json';
}

/** @return list<string> */
function rotman_load_recipient_prefs(): array
{
    $path = rotman_recipients_prefs_path();
    if (!is_file($path)) {
        return array_keys(rotman_approval_to_options());
    }
    $json = json_decode((string) file_get_contents($path), true);
    return rotman_normalize_approval_recipients(is_array($json) ? ($json['to'] ?? []) : []);
}

/** @param list<string> $recipients */
function rotman_save_recipient_prefs(array $recipients): void
{
    $dir = dirname(rotman_recipients_prefs_path());
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    file_put_contents(
        rotman_recipients_prefs_path(),
        json_encode(['to' => rotman_normalize_approval_recipients($recipients), 'cc' => rotman_approval_cc_email()], JSON_PRETTY_PRINT),
        LOCK_EX
    );
}

/**
 * Positions in PDF points from the upper-left corner of each supplied page.
 * A fifth text-field value defines its HTML input type.
 */
function rotman_form_pages(): array
{
    return [
        1 => [
            'text' => [
                'application_date' => ['Application date (day/month/year)', 346, 264, 180],
                'surname' => ['Student surname (family name)', 72, 372, 143],
                'given_name' => ['Student given name', 219, 372, 136],
                'english_name' => ['English name, if applicable', 360, 372, 141],
                'birth_date' => ['Student date of birth (day/month/year)', 72, 402, 143],
                'age' => ['Student age', 219, 402, 136],
                'citizenship' => ['Citizenship', 72, 433, 143],
                'first_language' => ['First language', 219, 433, 136],
                'email' => ['Student email', 360, 433, 141, 'email'],
                'sibling_name' => ['Sibling’s name', 72, 497, 143],
                'sibling_birth_date' => ['Sibling’s date of birth', 219, 497, 136],
                'father_surname' => ['Father’s family name', 105, 554, 145],
                'father_given_name' => ['Father’s given name', 255, 554, 146],
                'father_birth_date' => ['Father’s date of birth', 406, 554, 94],
                'mother_surname' => ['Mother’s family name', 109, 585, 140],
                'mother_given_name' => ['Mother’s given name', 255, 585, 146],
                'mother_birth_date' => ['Mother’s date of birth', 406, 585, 94],
                'home_street' => ['Permanent street address in home country', 72, 616, 329],
                'home_city' => ['Home city', 406, 616, 95],
                'home_province' => ['Home province or state', 72, 647, 143],
                'home_postal' => ['Home country and postal code', 219, 647, 136],
                'home_phone' => ['Home telephone', 360, 647, 141, 'tel'],
                'father_mobile' => ['Father’s cellular phone', 72, 678, 143, 'tel'],
                'father_work_phone' => ['Father’s work phone', 219, 678, 136, 'tel'],
                'father_email' => ['Father’s email', 360, 678, 141, 'email'],
                'mother_mobile' => ['Mother’s cellular phone', 72, 709, 143, 'tel'],
                'mother_work_phone' => ['Mother’s work phone', 219, 709, 136, 'tel'],
                'mother_email' => ['Mother’s email', 360, 709, 141, 'email'],
            ],
            'choices' => [
                'september' => ['yes' => ['September', 202, 306]],
                'november' => ['yes' => ['November', 280, 306]],
                'february' => ['yes' => ['February', 352, 306]],
                'april' => ['yes' => ['April', 421, 306]],
                'summer_camp' => ['yes' => ['Summer camp', 164, 324]],
                'winter_camp' => ['yes' => ['Winter camp', 257, 324]],
                'gender' => ['female' => ['Female', 403, 410], 'male' => ['Male', 451, 410]],
                'has_sibling' => ['yes' => ['I have a sibling applying to or attending Rotman', 71, 478]],
            ],
        ],
        2 => [
            'text' => [
                'host_surname' => ['Host’s family name', 141, 230, 145],
                'host_given_name' => ['Host’s first name', 342, 230, 159],
                'host_relationship' => ['Host’s relationship to student', 182, 249, 105],
                'host_street' => ['Host’s street address', 319, 249, 182],
                'host_city' => ['Host’s city', 95, 267, 73],
                'host_postal' => ['Host’s postal code', 305, 267, 68],
                'host_email' => ['Host’s email', 414, 267, 87, 'email'],
                'host_home_phone' => ['Host’s home phone', 141, 286, 146, 'tel'],
                'host_work_phone' => ['Host’s work phone', 360, 286, 141, 'tel'],
                'custodian_surname' => ['Custodian’s family name', 141, 431, 146],
                'custodian_given_name' => ['Custodian’s first name', 342, 431, 159],
                'custodian_relationship' => ['Custodian’s relationship to student', 182, 449, 105],
                'custodian_street' => ['Custodian’s street address', 319, 449, 182],
                'custodian_city' => ['Custodian’s city', 95, 468, 73],
                'custodian_postal' => ['Custodian’s postal code', 305, 468, 68],
                'custodian_email' => ['Custodian’s email', 414, 468, 87, 'email'],
                'custodian_home_phone' => ['Custodian’s home phone', 141, 487, 146, 'tel'],
                'custodian_work_phone' => ['Custodian’s work phone', 360, 487, 141, 'tel'],
                'current_grade' => ['Current grade', 263, 527, 238],
                'requested_grade' => ['Grade applying for', 227, 542, 274],
                'school_1' => ['Most recent school', 72, 619, 215],
                'school_1_city' => ['Most recent school city', 291, 619, 101],
                'school_1_country' => ['Most recent school country', 396, 619, 105],
                'school_1_from' => ['Most recent school dates attended, from', 72, 649, 143],
                'school_1_to' => ['Most recent school dates attended, to', 219, 649, 136],
                'school_1_grades' => ['Grades completed at most recent school', 360, 649, 141],
                'school_2' => ['Previous school', 72, 680, 215],
                'school_2_city' => ['Previous school city', 291, 680, 101],
                'school_2_country' => ['Previous school country', 396, 680, 105],
                'school_2_from' => ['Previous school dates attended, from', 72, 711, 143],
                'school_2_to' => ['Previous school dates attended, to', 219, 711, 136],
                'school_2_grades' => ['Grades completed at previous school', 360, 711, 141],
            ],
            'choices' => [
                'living_arrangement' => [
                    'homestay' => ['Request RASS homestay', 72, 160],
                    'private' => ['Student will live with the person listed below', 72, 218],
                ],
                'custodianship' => [
                    'homestay' => ['Request RASS homestay with the host parent as custodian', 72, 361],
                    'private' => ['Student’s custodian is the person listed below', 72, 406],
                ],
            ],
        ],
        3 => [
            'text' => [
                'care_card' => ['Ontario Care Card number', 392, 342, 110],
                'medical_details' => ['Medical condition or medication details', 72, 392, 429],
                'learning_details' => ['Learning, physical, social or behavioural details', 72, 453, 429],
                'publication_name' => ['Newspaper or magazine name', 291, 523, 69],
                'publication_contact' => ['Newspaper or magazine website or email', 365, 523, 154],
                'seminar_city' => ['Information seminar city', 333, 552, 95],
                'seminar_country' => ['Information seminar country', 432, 552, 87],
                'agency_name' => ['Name of agent', 72, 618, 215],
                'agency_contact' => ['Agent contact', 291, 618, 210],
                'agency_street' => ['Agent address', 72, 649, 128],
                'agency_city' => ['Agent city', 204, 649, 92],
                'agency_province' => ['Agent province', 299, 649, 93],
                'agency_postal' => ['Agent country and postal code', 396, 649, 105],
                'agency_phone' => ['Agent telephone', 72, 680, 143, 'tel'],
                'agency_fax' => ['Agent fax', 219, 680, 136, 'tel'],
                'agency_email' => ['Agent email', 360, 680, 141, 'email'],
            ],
            'choices' => [
                'immunization' => ['yes' => ['Immunization permission: Yes', 434, 148], 'no' => ['Immunization permission: No', 464, 148]],
                'field_trips' => ['yes' => ['Field trip permission: Yes', 72, 218], 'no' => ['Field trip permission: No', 102, 218]],
                'release' => ['yes' => ['Information release permission: Yes', 146, 280], 'no' => ['Information release permission: No', 176, 280]],
                'medical' => ['yes' => ['Medical condition or medication: Yes', 432, 366], 'no' => ['Medical condition or medication: No', 461, 366]],
                'learning' => ['yes' => ['Learning, physical, social or behavioural concern: Yes', 432, 428], 'no' => ['Learning, physical, social or behavioural concern: No', 461, 428]],
                'survey_friend' => ['yes' => ['Heard about Rotman from a friend or relative', 72, 530]],
                'survey_publication' => ['yes' => ['Heard about Rotman from a newspaper or magazine', 171, 530]],
                'survey_seminar' => ['yes' => ['Heard about Rotman at an information seminar', 72, 558]],
                'survey_agency' => ['yes' => ['Heard about Rotman from a study abroad agency', 72, 587]],
            ],
        ],
    ];
}

function rotman_required_fields(): array
{
    return ['surname', 'given_name', 'email'];
}

function rotman_field_limit(string $type): int
{
    return match ($type) {
        'email' => 254,
        'tel' => 50,
        default => 200,
    };
}

function rotman_collect_fields(array $input, array &$errors): array
{
    $values = [];
    foreach (rotman_form_pages() as $page) {
        foreach ($page['text'] as $key => $field) {
            $type = $field[4] ?? 'text';
            $value = $input[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                $errors[] = 'Some fields contain invalid text.';
                continue;
            }
            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
            $values[$key] = $value;
            if (($value === '' && in_array($key, rotman_required_fields(), true))
                || mb_strlen($value, 'UTF-8') > rotman_field_limit($type)
                || ($value !== '' && $type === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL))) {
                $errors[] = 'Enter a valid value for ' . $field[0] . '.';
            }
        }
        foreach ($page['choices'] as $key => $options) {
            if (is_string($input[$key] ?? null) && isset($options[$input[$key]])) {
                $values[$key] = $input[$key];
            }
        }
    }
    return $values;
}

function rotman_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rotman_pct_x(float $x): string
{
    return number_format(($x / ROTMAN_PAGE_WIDTH) * 100, 4, '.', '') . '%';
}

function rotman_pct_y(float $y): string
{
    return number_format(($y / ROTMAN_PAGE_HEIGHT) * 100, 4, '.', '') . '%';
}

function rotman_pct_w(float $w): string
{
    return number_format(($w / ROTMAN_PAGE_WIDTH) * 100, 4, '.', '') . '%';
}

/** Field box height as % of page — matches fillable PDF row height. */
function rotman_pct_field_h(): string
{
    return number_format((14 / ROTMAN_PAGE_HEIGHT) * 100, 4, '.', '') . '%';
}

function rotman_pct_check(): string
{
    return number_format((11 / ROTMAN_PAGE_WIDTH) * 100, 4, '.', '') . '%';
}

/** Stable public URL staff can copy and share with applicants. */
function rotman_public_form_url(): string
{
    if (is_file(__DIR__ . '/../includes/company_branding.php')) {
        require_once __DIR__ . '/../includes/company_branding.php';
        if (function_exists('pcvc_public_base_url')) {
            return rtrim(pcvc_public_base_url(), '/') . '/rotman-application.php';
        }
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    if (str_ends_with(strtolower($dir), '/helpers')) {
        $dir = substr($dir, 0, -8);
    }

    return $scheme . '://' . $host . $dir . '/rotman-application.php';
}

/**
 * Light HTML form sections (no PDF page images).
 *
 * @return list<array{title:string,hint?:string,fields:list<string>,choices:list<string>}>
 */
function rotman_html_sections(): array
{
    return [
        [
            'title' => 'Application timing',
            'hint' => 'Select the intake or camp you are applying for.',
            'fields' => ['application_date'],
            'choices' => ['september', 'november', 'february', 'april', 'summer_camp', 'winter_camp'],
        ],
        [
            'title' => 'Student information',
            'fields' => [
                'surname', 'given_name', 'english_name', 'birth_date', 'age',
                'citizenship', 'first_language', 'email',
            ],
            'choices' => ['gender', 'has_sibling'],
        ],
        [
            'title' => 'Sibling (if applicable)',
            'fields' => ['sibling_name', 'sibling_birth_date'],
            'choices' => [],
        ],
        [
            'title' => 'Parent information',
            'fields' => [
                'father_surname', 'father_given_name', 'father_birth_date',
                'mother_surname', 'mother_given_name', 'mother_birth_date',
                'father_mobile', 'father_work_phone', 'father_email',
                'mother_mobile', 'mother_work_phone', 'mother_email',
            ],
            'choices' => [],
        ],
        [
            'title' => 'Home address',
            'fields' => [
                'home_street', 'home_city', 'home_province', 'home_postal', 'home_phone',
            ],
            'choices' => [],
        ],
        [
            'title' => 'Living arrangement in Canada',
            'fields' => [
                'host_surname', 'host_given_name', 'host_relationship', 'host_street',
                'host_city', 'host_postal', 'host_email', 'host_home_phone', 'host_work_phone',
            ],
            'choices' => ['living_arrangement'],
        ],
        [
            'title' => 'Custodianship',
            'fields' => [
                'custodian_surname', 'custodian_given_name', 'custodian_relationship', 'custodian_street',
                'custodian_city', 'custodian_postal', 'custodian_email', 'custodian_home_phone', 'custodian_work_phone',
            ],
            'choices' => ['custodianship'],
        ],
        [
            'title' => 'School history',
            'fields' => [
                'current_grade', 'requested_grade',
                'school_1', 'school_1_city', 'school_1_country', 'school_1_from', 'school_1_to', 'school_1_grades',
                'school_2', 'school_2_city', 'school_2_country', 'school_2_from', 'school_2_to', 'school_2_grades',
            ],
            'choices' => [],
        ],
        [
            'title' => 'Permissions & medical',
            'fields' => ['care_card', 'medical_details', 'learning_details'],
            'choices' => ['immunization', 'field_trips', 'release', 'medical', 'learning'],
        ],
        [
            'title' => 'How did you hear about Rotman?',
            'fields' => [
                'publication_name', 'publication_contact', 'seminar_city', 'seminar_country',
                'agency_name', 'agency_contact', 'agency_street', 'agency_city', 'agency_province',
                'agency_postal', 'agency_phone', 'agency_fax', 'agency_email',
            ],
            'choices' => ['survey_friend', 'survey_publication', 'survey_seminar', 'survey_agency'],
        ],
    ];
}

/**
 * Flat field map for HTML rendering: name => [label, type].
 *
 * @return array<string, array{0:string,1:string}>
 */
function rotman_html_field_map(): array
{
    $map = [];
    foreach (rotman_form_pages() as $page) {
        foreach ($page['text'] as $name => $field) {
            $map[$name] = [$field[0], $field[4] ?? 'text'];
        }
    }

    return $map;
}

/**
 * @return array<string, array<string, string>>
 */
function rotman_html_choice_map(): array
{
    $map = [];
    foreach (rotman_form_pages() as $page) {
        foreach ($page['choices'] as $name => $options) {
            $map[$name] = [];
            foreach ($options as $value => $meta) {
                $map[$name][$value] = $meta[0];
            }
        }
    }

    return $map;
}

/** Confirmation email to the applicant after submission. */
function rotman_send_submission_receipt(string $email, string $fullName, string $reference): bool
{
    require_once __DIR__ . '/mail_smtp.php';
    $safeName = rotman_html($fullName !== '' ? $fullName : 'Applicant');
    $safeRef = rotman_html($reference);
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#16294b;line-height:1.55">'
        . '<p>Hello <strong>' . $safeName . '</strong>,</p>'
        . '<p>We received your Rotman Arts &amp; Science School international student application.</p>'
        . '<p>Your reference number is <strong>' . $safeRef . '</strong>. Keep this for follow-up.</p>'
        . '<p>Admissions will review your application. You will be contacted if more information is needed.</p>'
        . '<p style="color:#64748b;font-size:13px">This is an automated confirmation from Parrot Canada Visa Consultant / CCN Parrot Canada.</p>'
        . '</div>';

    $result = sendSMTPMailDetailed(
        $email,
        'Rotman application received — ' . $reference,
        $html
    );

    return !empty($result['ok']);
}
